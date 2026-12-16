<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\DocumentDeletionException;
use SymSvel\Module\Documents\Recovery\DeletionIntent;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * @internal Not wired to HTTP or DI. Explicit trusted publication only.
 * Consumer MUST durably retain the ID before prepare and establish committed
 * publication authority plus exclusive ownership across publish/withdrawal
 * before calling publishAuthorized. A static file is accessible at link(),
 * not only after metadata promotion. No authorization is inferred here.
 */
final readonly class ImagePublicProjectionService
{
    public function __construct(
        private DocumentRepository $documents,
        private ImageGenerationRepository $generations,
        private ImagePublicProjectionRepository $projections,
        private StorageOperatorInterface $storage,
        private UploadPreparer $preparer = new UploadPreparer(),
    ) {}

    /** Only metadata reservation; all physical bytes remain private. */
    public function prepare(string $generationId,string $slot,string $id): ImagePublicProjection
    {
        $this->documents->assertIndependentWrite();
        $generation = $this->generations->find($generationId)
            ?? throw new \RuntimeException('documents.lifecycle.not_found');
        $projection = ImagePublicProjection::prepare($generation,$slot,$id);
        $this->projections->reserve($projection);
        return $projection;
    }

    /**
     * Publish already re-encoded derivative bytes without another raster
     * decode. Verify a bounded private snapshot BEFORE exposing its bytes.
     * Any ambiguous failure preserves the claimed native evidence.
     */
    public function publishAuthorized(string $id): ImagePublicProjection
    {
        $this->documents->assertIndependentWrite();
        $projection = $this->projections->findPrepared($id)
            ?? throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        $this->projections->claim($projection);
        $source = $projection->source;
        $stream = $this->storage->openRead(StorageSpace::PRIVATE,$source->storageKey);
        try {
            $prepared = $this->preparer->prepareStream($stream,$projection->document->originalName,
                new UploadPolicy($source->size,[$source->mimeType=>substr($source->mimeType,6)]));
        } finally {
            fclose($stream);
        }
        try {
            if ($prepared->size !== $source->size || $prepared->mimeType !== $source->mimeType
                || !hash_equals($source->sha256,$prepared->sha256)) {
                throw self::integrityFailure();
            }
            $written = $this->storage->write(StorageSpace::PUBLIC,$projection->document->storageKey,$prepared->stream());
            if ($written->size !== $source->size || !hash_equals($source->sha256,$written->sha256)
                || (new DocumentRecovery($this->documents,$this->storage))->inspectCreation($id) !== RecoveryStatus::VERIFIED) {
                throw self::integrityFailure();
            }
            $this->projections->promoteVerified($projection);
            return $projection;
        } finally {
            $prepared->close();
        }
    }

    /**
     * @internal Delete only the exact committed public projection intent,
     * after the consumer has withdrawn its last authorized destination.
     * Exclusive ownership across the operation remains mandatory.
     * Leave journal acknowledgement to the consumer's next transaction.
     * Missing bytes are an ambiguous failure, never online success.
     */
    public function deleteWithdrawnBytes(DeletionIntent $intent): void
    {
        $this->documents->assertIndependentWrite();
        try {
            if ($intent->visibility !== DocumentVisibility::PUBLIC
                || !ImagePublicProjection::matchesPublicKey($intent->id,$intent->storageKey)
                || $this->documents->findDeletion($intent->id) != $intent) {
                throw new \RuntimeException('documents.lifecycle.recovery_conflict');
            }
            $this->documents->assertNoLiveDeletionTarget($intent);
            if (!$this->storage->delete(StorageSpace::PUBLIC,$intent->storageKey)) {
                throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
            }
        } catch (\Throwable $error) {
            throw new DocumentDeletionException($intent->id,$error);
        }
    }

    private static function integrityFailure(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.integrity');
    }
}
