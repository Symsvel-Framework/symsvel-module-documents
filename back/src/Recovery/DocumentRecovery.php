<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;

/**
 * @internal Maintenance primitive, not a business API or scheduled job.
 * All mutations require quiesced writers, the correct mounted storage and
 * exclusive operator access. Tooling must enforce this precondition.
 */
final class DocumentRecovery
{
    public function __construct(
        private readonly DocumentRepository $repository,
        private readonly StorageOperatorInterface $storage,
    ) {
    }

    /** @return list<string> */
    public function pendingIds(int $limit = 100, ?string $after = null): array
    {
        return $this->repository->pendingIds($limit, $after);
    }

    /** @return list<string> */
    public function deletionIds(int $limit = 100, ?string $after = null): array
    {
        return $this->repository->deletionIds($limit, $after);
    }

    /**
     * Maintenance-only correlation for a dedicated single-upload folder.
     * The caller owns the business intent and decides what to do with it.
     * Null means no metadata candidate, never verified physical absence.
     *
     * @return array{id: string, phase: 'pending'|'ready'|'deletion', visibility: DocumentVisibility, status: RecoveryStatus}|null
     */
    public function inspectExclusiveFolder(string $folder): ?array
    {
        $entry = $this->repository->findExclusiveFolderEntry($folder);
        if ($entry === null) {
            return null;
        }
        $record = $entry['record'];
        $status = match ($entry['phase']) {
            'pending' => $this->inspectCreation($record->id),
            'ready' => $this->inspectReady($record->id),
            'deletion' => $this->inspectDeletion($record->id),
        };
        if ($status === RecoveryStatus::NOT_FOUND) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }

        return ['id' => $record->id, 'phase' => $entry['phase'], 'visibility' => $record->visibility, 'status' => $status];
    }

    public function inspectReady(string $id): RecoveryStatus
    {
        $document = $this->repository->find($id);

        return null === $document ? RecoveryStatus::NOT_FOUND : $this->inspectBytes($document);
    }

    public function inspectCreation(string $id): RecoveryStatus
    {
        $document = $this->repository->findPending($id);

        return null === $document ? RecoveryStatus::NOT_FOUND : $this->inspectBytes($document);
    }

    public function inspectDeletion(string $id): RecoveryStatus
    {
        $intent = $this->repository->findDeletion($id);
        if (null === $intent) {
            return RecoveryStatus::NOT_FOUND;
        }
        $this->repository->assertNoLiveDeletionTarget($intent);

        return $this->storage->exists(StorageSpace::forDocument($intent->visibility), $intent->storageKey)
            ? RecoveryStatus::PRESENT : RecoveryStatus::NOT_VISIBLE;
    }

    // Never automatically promote a failed creation: the operator must decide
    // whether the unreferenced but intact document should become available.
    public function recoverCreation(string $id): void
    {
        $this->repository->assertIndependentWrite();
        $document = $this->repository->findPending($id);
        if (null === $document || RecoveryStatus::VERIFIED !== $this->inspectBytes($document)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->repository->markReady($id);
    }

    // This does not delete bytes. The operator must independently verify
    // absence (not merely a false exists() result) before invoking it.
    public function discardConfirmedMissingCreation(string $id): void
    {
        $this->repository->assertIndependentWrite();
        $document = $this->repository->findPending($id);
        if (null === $document || RecoveryStatus::NOT_VISIBLE !== $this->inspectBytes($document)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->repository->discardPending($document);
    }

    public function resumeDeletion(string $id): void
    {
        $this->repository->assertIndependentWrite();
        $intent = $this->requireDeletion($id);
        if (!$this->storage->delete(StorageSpace::forDocument($intent->visibility), $intent->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
        }
        $this->repository->completeDeletionIntent($intent);
    }

    // Independently verified absence is an explicit operator decision.
    // An inaccessible volume must never be treated as an empty one.
    public function acknowledgeConfirmedMissingDeletion(string $id): void
    {
        $this->repository->assertIndependentWrite();
        $intent = $this->requireDeletion($id);
        if ($this->storage->exists(StorageSpace::forDocument($intent->visibility), $intent->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->repository->completeDeletionIntent($intent);
    }

    private function requireDeletion(string $id): DeletionIntent
    {
        $intent = $this->repository->findDeletion($id)
            ?? throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        // A public projection retains a consumer-owned withdrawal journal.
        // Refuse BEFORE any physical operation, not after a restrictive FK
        // rejects generic acknowledgement.
        if (ImagePublicProjection::matchesPublicKey($intent->id,$intent->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $this->repository->assertNoLiveDeletionTarget($intent);

        return $intent;
    }

    private function inspectBytes(Document $document): RecoveryStatus
    {
        $space = StorageSpace::forDocument($document->visibility);
        if (!$this->storage->exists($space, $document->storageKey)) {
            return RecoveryStatus::NOT_VISIBLE;
        }
        $stream = $this->storage->openRead($space, $document->storageKey);
        try {
            $hash = hash_init('sha256');
            $size = 0;
            while (!feof($stream)) {
                $chunk = @fread($stream, 65536);
                if (false === $chunk || ('' === $chunk && !feof($stream))) {
                    throw new \RuntimeException('documents.storage.read_failed');
                }
                $size += strlen($chunk);
                if ($size > $document->size) {
                    return RecoveryStatus::MISMATCH;
                }
                hash_update($hash, $chunk);
            }

            return $size === $document->size && hash_equals($document->sha256, hash_final($hash))
                ? RecoveryStatus::VERIFIED : RecoveryStatus::MISMATCH;
        } finally {
            fclose($stream);
        }
    }
}
