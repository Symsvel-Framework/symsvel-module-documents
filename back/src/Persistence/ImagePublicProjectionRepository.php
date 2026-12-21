<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Persistence;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Recovery\DeletionIntent;

/** @internal Metadata only; consumer owns authority and reference lifecycle. */
final readonly class ImagePublicProjectionRepository
{
    private const TABLE = 'symsvel_image_public_projections';
    private DocumentRepository $documents;
    private ImageGenerationRepository $generations;

    public function __construct(private Connection $connection)
    {
        $this->documents = new DocumentRepository($connection);
        $this->generations = new ImageGenerationRepository($connection);
    }

    public function reserve(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->generations->find($projection->generation->id) != $projection->generation
                || $this->documents->findDeletion($projection->document->id) !== null) {
                throw self::conflict();
            }
            $this->documents->reserveGenerationOutput($projection->document);
            $this->connection->insert(self::TABLE,[
                'document_id'=>$projection->document->id,'generation_id'=>$projection->generation->id,
                'slot'=>$projection->slot,'state'=>'prepared',
            ]);
        });
    }

    /**
     * @internal Indexed lookup, including incomplete projections. No public
     * access grant. Callers must inspect the exact state before using an ID.
     */
    public function projectionIdForSlot(\SymSvel\Module\Documents\Image\ImageGeneration $generation,string $slot): ?string
    {
        $canonical = ImagePublicProjection::canonicalSlot($generation,$slot);
        $id = $this->connection->fetchOne(
            'SELECT document_id FROM '.self::TABLE.' WHERE generation_id = ? AND slot = ?',[$generation->id,$canonical],
        );
        if ($id === false) return null;
        self::assertId($id);
        return $id;
    }

    public function findPrepared(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'prepared');
    }

    public function findPublishing(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'publishing');
    }

    public function find(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'ready');
    }

    /** Single irreversible online claim; no blind retry on interruption. */
    public function claim(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->findPrepared($projection->document->id) != $projection
                || $this->connection->update(self::TABLE,['state'=>'publishing'],[
                    'document_id'=>$projection->document->id,'state'=>'prepared',
                ]) !== 1) {
                throw self::conflict();
            }
        });
    }

    /** Caller MUST have verified public bytes and retained publication authority. */
    public function promoteVerified(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->findPublishing($projection->document->id) != $projection) {
                throw self::conflict();
            }
            $this->documents->markPublicProjectionReady($projection->document);
            if ($this->connection->update(self::TABLE,['state'=>'ready'],[
                'document_id'=>$projection->document->id,'state'=>'publishing',
            ]) !== 1) throw self::conflict();
        });
    }

    /**
     * @internal Consumer owns the enclosing transaction and exclusive
     * publication/withdrawal authority. Detach all business references
     * first; propagate exceptions so FK conflicts roll back the whole unit.
     * Retain the returned native intent in the same transaction.
     * No filesystem mutation, no deletion of private source or generation.
     */
    public function requestWithdrawalInTransaction(ImagePublicProjection $projection): DeletionIntent
    {
        return $this->withdrawInTransaction($projection,'ready');
    }

    /**
     * @internal Maintenance only, after inspection and explicit abandonment
     * decision. Never interrupt a live publisher. Caller must ensure all
     * writers quiesced, correct volume and exclusive access; same enclosing
     * transaction and business correlation contract as ready withdrawal.
     */
    public function requestIncompleteWithdrawalInTransaction(ImagePublicProjection $projection,string $state): DeletionIntent
    {
        if (!in_array($state,['prepared','publishing'],true)) throw self::conflict();
        return $this->withdrawInTransaction($projection,$state);
    }

    private function withdrawInTransaction(ImagePublicProjection $projection,string $state): DeletionIntent
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        $id = $projection->document->id;
        if ($this->read($id,$state) != $projection
            || $this->connection->delete(self::TABLE,[
                'document_id'=>$id,'generation_id'=>$projection->generation->id,
                'slot'=>$projection->slot,'state'=>$state,
            ]) !== 1) {
            throw self::conflict();
        }
        $this->documents->requestPublicProjectionDeletionInTransaction(
            $projection->document,$state === 'ready' ? 'ready' : 'pending',
        );
        return $this->documents->findDeletion($id) ?? throw self::conflict();
    }

    /** @return list<string> */
    public function incompleteIds(int $limit=100,?string $after=null): array
    {
        if ($limit < 1 || $limit > 1000) throw self::conflict();
        if ($after !== null) self::assertId($after);
        $query = $this->connection->createQueryBuilder()->select('document_id')->from(self::TABLE)
            ->where('state IN (:prepared, :publishing)')
            ->setParameters(['prepared'=>'prepared','publishing'=>'publishing'])
            ->orderBy('document_id','ASC')->setMaxResults($limit);
        if ($after !== null) $query->andWhere('document_id > :after')->setParameter('after',$after);
        return $query->executeQuery()->fetchFirstColumn();
    }

    private function read(string $id,string $state): ?ImagePublicProjection
    {
        self::assertId($id);
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE document_id = ? AND state = ?',[$id,$state],
        );
        if ($row === false) return null;
        $generation = $this->generations->find($row['generation_id']);
        $document = $state === 'ready' ? $this->documents->find($id) : $this->documents->findPending($id);
        if ($generation === null || $document === null) {
            throw new \UnexpectedValueException('documents.metadata.corrupt');
        }
        try {
            return new ImagePublicProjection($generation,$row['slot'],$document);
        } catch (\InvalidArgumentException $error) {
            throw new \UnexpectedValueException('documents.metadata.corrupt',0,$error);
        }
    }

    private static function assertId(string $id): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.recovery_conflict');
    }
}
