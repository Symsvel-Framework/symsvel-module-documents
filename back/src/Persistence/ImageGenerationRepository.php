<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use SymSvel\Module\Documents\Image\ImageUsage;

/**
 * @internal Metadata only, no filesystem mutation or authorization.
 * Reserve all rows before writing derivative bytes; publish the generation
 * only after every derivative is independently ready and verified by caller.
 */
final readonly class ImageGenerationRepository
{
    private const TABLE = 'symsvel_image_generations';
    private const SLOTS = 'symsvel_image_generation_slots';
    private DocumentRepository $documents;

    public function __construct(private Connection $connection)
    {
        $this->documents = new DocumentRepository($connection);
    }

    /** @internal Advisory early check; the primary key remains authoritative. */
    public function assertUnusedId(string $id): void
    {
        if (!self::validId($id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        if ($this->connection->fetchOne('SELECT id FROM '.self::TABLE.' WHERE id = ?',[$id]) !== false) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
    }

    public function reserve(ImageGeneration $generation): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($generation): void {
            if ($this->documents->findImageOriginal($generation->original->id) != $generation->original) {
                throw self::conflict();
            }
            $this->connection->insert(self::TABLE,[
                'id'=>$generation->id,'original_id'=>$generation->original->id,
                'original_sha256'=>$generation->original->sha256,'image_usage'=>$generation->usage->value,
                'policy'=>ImagePolicyCodec::encode($generation->policy),'policy_revision'=>$generation->policyRevision,
                'plan_version'=>$generation->plan->version,
                'width'=>$generation->width,'height'=>$generation->height,'confirmed'=>$generation->confirmed ? 1 : 0,
                'created_at'=>$generation->createdAt,'state'=>'pending',
            ],['created_at'=>Types::DATETIME_IMMUTABLE]);
            foreach ($generation->outputs as $slot=>$document) {
                $this->documents->reserveGenerationOutput($document);
                $this->connection->insert(self::SLOTS,[
                    'generation_id'=>$generation->id,'slot'=>$slot,'document_id'=>$document->id,
                ]);
            }
        });
    }

    public function find(string $id): ?ImageGeneration
    {
        return $this->read($id,'ready',true);
    }

    public function findPending(string $id): ?ImageGeneration
    {
        return $this->read($id,'pending',false);
    }

    /**
     * Caller MUST verify every physical file, including the original.
     * All derivatives and generation become ready in one DB transaction.
     */
    public function promoteVerified(ImageGeneration $generation): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($generation): void {
            if ($this->findPending($generation->id) != $generation) {
                throw self::conflict();
            }
            foreach ($generation->outputs as $output) {
                $this->documents->markGenerationOutputReady($output,$generation->id);
            }
            if ($this->connection->update(self::TABLE,['state'=>'ready'],['id'=>$generation->id,'state'=>'pending']) !== 1) {
                throw self::conflict();
            }
        });
    }

    /**
     * @internal Explicit maintenance abandonment after inspection.
     * Transfer each pending derivative to the existing durable deletion
     * journal in the same transaction. Never mutate the filesystem here.
     *
     * @return list<string> Derivative deletion intent IDs.
     */
    public function abandonPending(ImageGeneration $generation): array
    {
        return $this->withdraw($generation,'pending');
    }

    /**
     * @internal Maintenance only. Caller must establish that no business
     * reference or public projection requires this exact generation.
     * Restrictive foreign keys remain authoritative in the transaction.
     *
     * @return list<string> Derivative deletion intent IDs.
     */
    public function retireReady(ImageGeneration $generation): array
    {
        return $this->withdraw($generation,'ready');
    }

    /** @return list<string> */
    private function withdraw(ImageGeneration $generation, string $state): array
    {
        $this->documents->assertIndependentWrite();
        return $this->connection->transactional(fn (): array => $this->withdrawInTransaction($generation,$state));
    }

    /**
     * @internal Atomic metadata staging for explicit deletion of an unused
     * private original AND its exact ready generations. The consumer owns
     * the enclosing transaction, authorization, locks, reference checks and
     * durable correlation of the returned IDs. It must detach its business
     * links first and propagate any exception to roll back the entire unit.
     * Never use for public projections or run physical deletion here.
     *
     * @param list<string> $generationIds Complete, explicitly authorized set.
     * @return list<string> Deletion intent IDs, original last.
     */
    public function requestOriginalDeletionInTransaction(Document $original,array $generationIds): array
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        if ($original->visibility !== DocumentVisibility::PRIVATE || !array_is_list($generationIds)
            || count($generationIds) > 1000 || $this->documents->findImageOriginal($original->id) != $original) {
            throw self::conflict();
        }
        $generations = [];
        foreach ($generationIds as $id) {
            if (!is_string($id) || !self::validId($id) || isset($generations[$id])) {
                throw self::conflict();
            }
            $generation = $this->find($id);
            if ($generation === null || $generation->original != $original) {
                throw self::conflict();
            }
            $generations[$id] = $generation;
        }
        // Every source relation must disappear before deletion of the
        // original. An omitted or pending generation, a concurrent new
        // generation or another protected reference blocks the final FK.
        $ids = [];
        foreach ($generations as $generation) {
            foreach ($this->withdrawInTransaction($generation,'ready') as $id) {
                $ids[] = $id;
            }
        }
        $this->documents->requestOriginalDeletionInTransaction($original);
        $ids[] = $original->id;
        return $ids;
    }

    /** @return list<string> */
    private function withdrawInTransaction(ImageGeneration $generation,string $state): array
    {
        $current = $state === 'ready' ? $this->find($generation->id) : $this->findPending($generation->id);
        if ($current != $generation) {
            throw self::conflict();
        }
        $ids = [];
        foreach ($generation->outputs as $slot=>$output) {
            if ($this->connection->delete(self::SLOTS,[
                'generation_id'=>$generation->id,'slot'=>$slot,'document_id'=>$output->id,
            ]) !== 1) {
                throw self::conflict();
            }
            $this->documents->requestGenerationOutputDeletion($output,$state);
            $ids[] = $output->id;
        }
        if ($this->connection->delete(self::TABLE,['id'=>$generation->id,'state'=>$state]) !== 1) {
            throw self::conflict();
        }
        return $ids;
    }

    /**
     * @internal Explicit maintenance inventory for one original. No implicit
     * latest/current selection, and no eligibility-to-delete inference.
     *
     * @return list<string>
     */
    public function readyIdsForOriginal(string $originalId, int $limit = 100, ?string $after = null): array
    {
        if (!self::validId($originalId) || $limit < 1 || $limit > 1000
            || ($after !== null && !self::validId($after))) {
            throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
        }
        $query = $this->connection->createQueryBuilder()->select('id')->from(self::TABLE)
            ->where('original_id = :original')->setParameter('original',$originalId)
            ->andWhere('state = :state')->setParameter('state','ready')
            ->orderBy('id','ASC')->setMaxResults($limit);
        if ($after !== null) {
            $query->andWhere('id > :after')->setParameter('after',$after);
        }
        return $query->executeQuery()->fetchFirstColumn();
    }

    /** @return list<string> */
    public function pendingIds(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 1000 || ($after !== null && !self::validId($after))) {
            throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
        }
        $query = $this->connection->createQueryBuilder()->select('id')->from(self::TABLE)
            ->where('state = :state')->setParameter('state','pending')->orderBy('id','ASC')->setMaxResults($limit);
        if ($after !== null) {
            $query->andWhere('id > :after')->setParameter('after',$after);
        }
        return $query->executeQuery()->fetchFirstColumn();
    }

    private function read(string $id, string $state, bool $readyOutputs): ?ImageGeneration
    {
        if (!self::validId($id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = ? AND state = ?',[$id,$state]);
        if ($row === false) {
            return null;
        }
        try {
            $original = $this->documents->findImageOriginal((string)$row['original_id']);
            $width = filter_var($row['width'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $height = filter_var($row['height'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $planVersion = filter_var($row['plan_version'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $confirmed = (string)$row['confirmed'];
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$row['created_at'],new \DateTimeZone('UTC'));
            if ($original === null || !hash_equals($original->sha256,(string)$row['original_sha256'])
                || $width === false || $height === false || $planVersion === false || !in_array($confirmed,['0','1'],true)
                || $date === false || $date->format('Y-m-d H:i:s') !== $row['created_at']) {
                throw self::corrupt();
            }
            $policy = ImagePolicyCodec::decode((string)$row['policy']);
            if (ImagePolicyCodec::encode($policy) !== $row['policy']) {
                throw self::corrupt();
            }
            $usage = ImageUsage::from((string)$row['image_usage']);
            $plan = ImageImportPlan::forImage($policy,$width,$height,$original->size,usage:$usage,version:$planVersion);
            $slots = [];
            $query = $this->connection->createQueryBuilder()->select('slot','document_id')->from(self::SLOTS)
                ->where('generation_id = :id')->setParameter('id',$id)->setMaxResults(5);
            foreach ($query->executeQuery()->fetchAllAssociative() as $link) {
                $slot = (string)$link['slot'];
                if (isset($slots[$slot]) || ($plan->variants[$slot]['mode'] ?? null) !== 'generate') {
                    throw self::corrupt();
                }
                $slots[$slot] = (string)$link['document_id'];
            }
            $outputs = [];
            foreach ($plan->variants as $slot=>$variant) {
                if ($variant['mode'] !== 'generate') {
                    continue;
                }
                $documentId = $slots[$slot] ?? throw self::corrupt();
                $document = $this->documents->find($documentId);
                if ($document === null && !$readyOutputs) {
                    $document = $this->documents->findPending($documentId);
                }
                if ($document === null) {
                    if ($state === 'pending' && $readyOutputs) {
                        throw self::conflict();
                    }
                    throw self::corrupt();
                }
                $outputs[$slot] = $document;
            }
            return new ImageGeneration(
                $id,$original,$policy,(string)$row['policy_revision'],$usage,$width,$height,$confirmed === '1',$outputs,$date,$planVersion,
            );
        } catch (\InvalidArgumentException | \DomainException | \ValueError $error) {
            throw self::corrupt();
        }
    }

    private static function validId(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D',$id) === 1;
    }

    private static function corrupt(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('documents.metadata.corrupt');
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.incomplete');
    }
}
