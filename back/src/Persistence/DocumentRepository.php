<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Recovery\DeletionIntent;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Storage\StoragePathResolver;

/** @internal Metadata persistence only; no authorization or filesystem mutation. */
final class DocumentRepository
{
    private const TABLE = 'symsvel_documents';
    private const DELETIONS = 'symsvel_document_deletions';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function insert(Document $document): void
    {
        $this->persist($document, 'ready');
    }

    public function assertIndependentWrite(): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
    }

    public function reserve(Document $document): void
    {
        $this->assertIndependentWrite();
        $this->persist($document, 'pending');
    }

    /** @internal Reserve a derivative within its enclosing generation transaction. */
    public function reserveGenerationOutput(Document $document): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        $this->persist($document, 'pending');
    }

    public function markReady(string $id): void
    {
        $this->assertIndependentWrite();
        if (false !== $this->connection->fetchOne(
            'SELECT document_id FROM symsvel_image_generation_slots WHERE document_id = ?
             UNION ALL SELECT document_id FROM symsvel_image_public_projections WHERE document_id = ?', [$id,$id],
        )) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        if (1 !== $this->connection->update(self::TABLE, ['state' => 'ready'], ['id' => $id, 'state' => 'pending'])) {
            throw new \RuntimeException('documents.lifecycle.incomplete');
        }
    }

    /** @internal Only within the atomic promotion of the owning generation. */
    public function markGenerationOutputReady(Document $document, string $generationId): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        if ($this->connection->fetchOne(
            'SELECT generation_id FROM symsvel_image_generation_slots WHERE document_id = ?', [$document->id],
        ) !== $generationId || $this->findPending($document->id) != $document
            || 1 !== $this->connection->update(self::TABLE, ['state'=>'ready'], [
                'id'=>$document->id,'state'=>'pending','storage_identity'=>$document->storageIdentity(),
            ])) {
            throw new \RuntimeException('documents.lifecycle.incomplete');
        }
    }

    /** @internal Atomic promotion of the owning public projection. */
    public function markPublicProjectionReady(Document $document): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        if ($document->visibility !== DocumentVisibility::PUBLIC
            || $this->connection->fetchOne(
                'SELECT state FROM symsvel_image_public_projections WHERE document_id = ?',[$document->id],
            ) !== 'publishing' || $this->findPending($document->id) != $document
            || $this->connection->update(self::TABLE,['state'=>'ready'],[
                'id'=>$document->id,'state'=>'pending','storage_identity'=>$document->storageIdentity(),
            ]) !== 1) {
            throw new \RuntimeException('documents.lifecycle.incomplete');
        }
    }

    private function persist(Document $document, string $state): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $document->id,
            'original_name' => $document->originalName,
            'storage_key' => $document->storageKey,
            'storage_identity' => $document->storageIdentity(),
            'mime_type' => $document->mimeType,
            'size' => $document->size,
            'sha256' => $document->sha256,
            'visibility' => $document->visibility->value,
            'created_at' => $document->createdAt,
            'state' => $state,
        ], [
            'size' => Types::BIGINT,
            'created_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function find(string $id): ?Document
    {
        return $this->findByState($id, 'ready');
    }

    public function findPending(string $id): ?Document
    {
        return $this->findByState($id, 'pending');
    }

    /** @internal Image sources must never be outputs of another generation. */
    public function findImageOriginal(string $id): ?Document
    {
        return $this->findByState($id,'ready',true);
    }

    private function findByState(string $id, string $state, bool $originalOnly = false): ?Document
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE id = ? AND state = ?'
            .($originalOnly ? ' AND NOT EXISTS (SELECT 1 FROM symsvel_image_generation_slots s WHERE s.document_id = '.self::TABLE.'.id)' : ''),
            [$id, $state],
            [ParameterType::STRING, ParameterType::STRING],
        );
        if (false === $row) {
            return null;
        }

        try {
            $size = filter_var($row['size'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['created_at'], new \DateTimeZone('UTC'));
            if (false === $size || false === $date || $date->format('Y-m-d H:i:s') !== $row['created_at']) {
                throw new \UnexpectedValueException('documents.metadata.corrupt');
            }
            $document = new Document(
                (string) $row['id'],
                (string) $row['original_name'],
                (string) $row['storage_key'],
                (string) $row['mime_type'],
                $size,
                (string) $row['sha256'],
                DocumentVisibility::from((string) $row['visibility']),
                $date,
            );
            if (!hash_equals($document->storageIdentity(), (string) $row['storage_identity'])) {
                throw new \UnexpectedValueException('documents.metadata.corrupt');
            }

            return $document;
        } catch (\InvalidArgumentException | \ValueError $exception) {
            throw new \UnexpectedValueException('documents.metadata.corrupt', 0, $exception);
        }
    }

    /**
     * Remove ready metadata and record durable deletion intent in one DB
     * transaction. Foreign-key restrictions must succeed before disk mutation.
     */
    public function requestDeletion(string $id): ?Document
    {
        $this->assertIndependentWrite();

        return $this->connection->transactional(function () use ($id): ?Document {
            $document = $this->find($id);
            if (null === $document) {
                if (false !== $this->connection->fetchOne('SELECT id FROM '.self::DELETIONS.' WHERE id = ?', [$id])) {
                    throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
                }

                return null;
            }

            if (ImagePublicProjection::matchesPublicKey($document->id,$document->storageKey)) {
                throw new \RuntimeException('documents.lifecycle.recovery_conflict');
            }
            $this->recordDeletionIntent($document);

            if (1 !== $this->connection->delete(self::TABLE, ['id' => $id, 'state' => 'ready'])) {
                throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
            }

            return $document;
        });
    }

    /** @internal Inside withdrawal of the owning generation. */
    public function requestGenerationOutputDeletion(Document $document, string $state): void
    {
        $this->requestDeletionForState($document,$state);
    }

    /**
     * @internal Stage the original's deletion in the consumer's transaction.
     * All business and generation links must have been detached first.
     * Never delete physical bytes before the enclosing transaction commits.
     */
    public function requestOriginalDeletionInTransaction(Document $document): void
    {
        $this->requestDeletionForState($document,'ready');
    }

    /** @internal Projection owner has detached its exact link in this transaction. */
    public function requestPublicProjectionDeletionInTransaction(Document $document,string $state): void
    {
        if ($document->visibility !== DocumentVisibility::PUBLIC
            || !ImagePublicProjection::matchesPublicKey($document->id,$document->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->requestDeletionForState($document,$state);
    }

    private function requestDeletionForState(Document $document,string $state): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        // The consumer or generation repository must have detached its
        // exact links in this transaction. Other FK restrictions remain active.
        if (!in_array($state,['pending','ready'],true)
            || $this->findByState($document->id,$state) != $document) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->recordDeletionIntent($document);
        if (1 !== $this->connection->delete(self::TABLE, [
            'id'=>$document->id,'state'=>$state,'storage_identity'=>$document->storageIdentity(),
        ])) {
            throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
        }
    }

    private function recordDeletionIntent(Document $document): void
    {
        $this->connection->insert(self::DELETIONS, [
            'id' => $document->id,
            'storage_key' => $document->storageKey,
            'storage_identity' => $document->storageIdentity(),
            'visibility' => $document->visibility->value,
            'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    /** @internal Maintenance routing; no business access grant. */
    public function generationIdForOutput(string $id): ?string
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $owner = $this->connection->fetchOne(
            'SELECT generation_id FROM symsvel_image_generation_slots WHERE document_id = ?', [$id],
        );
        if ($owner === false) {
            return null;
        }
        if (!is_string($owner) || 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $owner)) {
            throw new \UnexpectedValueException('documents.metadata.corrupt');
        }
        return $owner;
    }

    /** @internal Route pending projection evidence through its owning service. */
    public function isPublicProjection(string $id): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        return $this->connection->fetchOne(
            'SELECT document_id FROM symsvel_image_public_projections WHERE document_id = ?',[$id],
        ) !== false;
    }

    /** @return list<string> */
    public function pendingIds(int $limit = 100, ?string $after = null): array
    {
        return $this->recoveryIds(self::TABLE, $limit, $after, true);
    }

    /** @return list<string> */
    public function deletionIds(int $limit = 100, ?string $after = null): array
    {
        return $this->recoveryIds(self::DELETIONS, $limit, $after, false);
    }

    /** @return list<string> */
    private function recoveryIds(string $table, int $limit, ?string $after, bool $pending): array
    {
        if ($limit < 1 || $limit > 1000 || (null !== $after && 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $after))) {
            throw new \InvalidArgumentException('documents.lifecycle.invalid_recovery_query');
        }
        $query = $this->connection->createQueryBuilder()->select('id')->from($table)->orderBy('id', 'ASC')->setMaxResults($limit);
        if ($pending) {
            $query->andWhere('state = :state')->setParameter('state', 'pending');
        }
        if (null !== $after) {
            $query->andWhere('id > :after')->setParameter('after', $after);
        }

        return $query->executeQuery()->fetchFirstColumn();
    }

    /**
     * Maintenance only: locate an entry in a caller-reserved single-document
     * folder, including pending and deletion evidence. Never infer absence of
     * bytes from absence of metadata. Not a business listing or access grant.
     *
     * @return array{phase: 'pending'|'ready'|'deletion', record: Document|DeletionIntent}|null
     */
    public function findExclusiveFolderEntry(string $folder): ?array
    {
        $prefix = (new StoragePathResolver())->validateKey($folder).'/';
        // Escape SQL wildcards; detect case variants consistently on all
        // supported engines, then require the exact canonical byte spelling.
        $pattern = strtr(strtolower($prefix), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $entries = [];
        foreach ([self::TABLE, self::DELETIONS] as $table) {
            $query = $this->connection->createQueryBuilder()
                ->select('id', 'storage_key')
                ->from($table)
                ->where("LOWER(storage_key) LIKE :prefix ESCAPE '!'")
                ->setParameter('prefix', $pattern)
                ->setMaxResults(2);
            if ($table === self::TABLE) {
                $query->addSelect('state');
            }
            foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
                $key = (string) $row['storage_key'];
                $id = (string) $row['id'];
                // A descendant, case collision, unexpected filename, or more
                // than one candidate is ambiguous; preserve everything.
                if ($entries !== [] || !str_starts_with($key, $prefix)
                    || 1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)
                    || 1 !== preg_match('/\A'.preg_quote($id, '/').'\.[a-z0-9]{1,12}\z/D', substr($key, strlen($prefix)))) {
                    throw new \RuntimeException('documents.lifecycle.recovery_conflict');
                }
                $phase = $table === self::DELETIONS ? 'deletion' : $row['state'];
                $record = match ($phase) {
                    'pending' => $this->findPending($id),
                    'ready' => $this->find($id),
                    'deletion' => $this->findDeletion($id),
                    default => throw new \RuntimeException('documents.lifecycle.recovery_conflict'),
                };
                if ($record === null || $record->storageKey !== $key) {
                    throw new \RuntimeException('documents.lifecycle.recovery_conflict');
                }
                $entries[] = ['phase' => $phase, 'record' => $record];
            }
        }

        return $entries[0] ?? null;
    }

    public function findDeletion(string $id): ?DeletionIntent
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::DELETIONS.' WHERE id = ?', [$id]);
        if (false === $row) {
            return null;
        }
        try {
            return new DeletionIntent(
                (string) $row['id'],
                (string) $row['storage_key'],
                DocumentVisibility::from((string) $row['visibility']),
                (string) $row['storage_identity'],
            );
        } catch (\InvalidArgumentException | \ValueError $exception) {
            throw new \UnexpectedValueException('documents.metadata.corrupt', 0, $exception);
        }
    }

    public function assertNoLiveDeletionTarget(DeletionIntent $intent): void
    {
        if (false !== $this->connection->fetchOne(
            'SELECT id FROM '.self::TABLE.' WHERE id = ? OR storage_identity = ?',
            [$intent->id, $intent->storageIdentity],
        )) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
    }

    public function discardPending(Document $document): void
    {
        $this->assertIndependentWrite();
        if ($this->generationIdForOutput($document->id) !== null || $this->isPublicProjection($document->id)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        if (1 !== $this->connection->delete(self::TABLE, [
            'id' => $document->id,
            'storage_identity' => $document->storageIdentity(),
            'state' => 'pending',
        ])) {
            throw new \RuntimeException('documents.lifecycle.incomplete');
        }
    }

    public function completeDeletion(Document $document): void
    {
        $this->completeDeletionIntent(new DeletionIntent(
            $document->id, $document->storageKey, $document->visibility, $document->storageIdentity(),
        ));
    }

    public function completeDeletionIntent(DeletionIntent $intent): void
    {
        $this->assertIndependentWrite();
        if (ImagePublicProjection::matchesPublicKey($intent->id,$intent->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->removeDeletionIntent($intent);
    }

    /**
     * @internal Acknowledge a private intent atomically with consumer progress.
     * Caller MUST have observed successful deletion by deletePreparedBytes,
     * or independently confirmed absence under the maintenance contract.
     * No filesystem I/O, no inference from absence of database metadata.
     * Consumer owns the enclosing transaction and must propagate failures.
     */
    public function completeDeletionIntentInTransaction(DeletionIntent $intent): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        if ($intent->visibility !== DocumentVisibility::PRIVATE) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->acknowledgeInTransaction($intent);
    }

    /** @internal Exact public projection only; same evidence contract as private deletion. */
    public function completePublicProjectionDeletionInTransaction(DeletionIntent $intent): void
    {
        if (!$this->connection->isAutoCommit() || !$this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
        if ($intent->visibility !== DocumentVisibility::PUBLIC
            || !ImagePublicProjection::matchesPublicKey($intent->id,$intent->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->acknowledgeInTransaction($intent);
    }

    private function acknowledgeInTransaction(DeletionIntent $intent): void
    {
        if ($this->findDeletion($intent->id) != $intent) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->assertNoLiveDeletionTarget($intent);
        $this->removeDeletionIntent($intent);
    }

    private function removeDeletionIntent(DeletionIntent $intent): void
    {
        if (1 !== $this->connection->delete(self::DELETIONS, [
            'id' => $intent->id,
            'storage_identity' => $intent->storageIdentity,
        ])) {
            throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
        }
    }
}
