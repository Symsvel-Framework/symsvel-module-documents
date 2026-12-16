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
use SymSvel\Module\Documents\Upload\PreparedUpload;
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
        // The raw original must NEVER enter this byte-copy path.
        if ($projection->reencodedOriginal) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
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
            return $this->publishSnapshot($projection,$prepared);
        } finally {
            $prepared->close();
        }
    }

    /**
     * @internal Authorized one-shot original-size publication.
     * Consumer retains the new opaque ID, committed authority and exclusive
     * publication ownership BEFORE calling. No raw-copy fallback, no
     * automatic retry or re-encoding of a retained incomplete attempt.
     * Temporary snapshot is not a permanent additional private derivative.
     */
    public function publishOriginalAuthorized(
        string $generationId,string $id,ImageGenerationService $encoder,?int $businessMaxBytes = null,
    ): ImagePublicProjection {
        $this->documents->assertIndependentWrite();
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $generation = $this->generations->find($generationId)
            ?? throw new \RuntimeException('documents.lifecycle.not_found');
        $slot = array_key_first($generation->plan->publicOriginalRepresentation($generation->confirmed)->variants);
        if ($this->projections->projectionIdForSlot($generation,$slot) !== null
            || $this->documents->find($id) !== null || $this->documents->findPending($id) !== null
            || $this->documents->findDeletion($id) !== null) {
            throw new \RuntimeException('documents.lifecycle.recovery_conflict');
        }
        $snapshot = $encoder->preparePublicOriginal($generation,$businessMaxBytes);
        try {
            $projection = ImagePublicProjection::prepareReencodedOriginal($generation,$id,$snapshot);
            $this->projections->reserve($projection);
            $this->projections->claim($projection);
            return $this->publishSnapshot($projection,$snapshot);
        } finally {
            $snapshot->close();
        }
    }

    private function publishSnapshot(ImagePublicProjection $projection,PreparedUpload $snapshot): ImagePublicProjection
    {
        $document = $projection->document;
        if ($snapshot->size !== $document->size || $snapshot->mimeType !== $document->mimeType
            || !hash_equals($document->sha256,$snapshot->sha256)) {
            throw self::integrityFailure();
        }
        $written = $this->storage->write(StorageSpace::PUBLIC,$document->storageKey,$snapshot->stream());
        if ($written->size !== $document->size || !hash_equals($document->sha256,$written->sha256)
            || (new DocumentRecovery($this->documents,$this->storage))->inspectCreation($document->id) !== RecoveryStatus::VERIFIED) {
            throw self::integrityFailure();
        }
        $this->projections->promoteVerified($projection);
        return $projection;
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
