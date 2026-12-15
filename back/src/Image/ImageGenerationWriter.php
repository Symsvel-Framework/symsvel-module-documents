<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Persist only verified, complete worker output sets.
 * Repositories must share the same DB connection and storage volume.
 * Caller owns snapshots; this class does not decode or authorize images.
 */
final readonly class ImageGenerationWriter
{
    private DocumentRecovery $integrity;

    public function __construct(
        private DocumentRepository $documents,
        private ImageGenerationRepository $generations,
        private StorageOperatorInterface $storage,
    ) {
        $this->integrity = new DocumentRecovery($documents,$storage);
    }

    /** @internal Early collision check, not a reservation or replay lock. */
    public function assertAvailableId(?string $generationId): void
    {
        if ($generationId !== null) {
            $this->generations->assertUnusedId($generationId);
        }
    }

    /** @param array<string,PreparedUpload> $outputs Trusted collected worker snapshots. */
    public function store(ImageGeneration $generation, array $outputs): void
    {
        $this->documents->assertIndependentWrite();
        if (array_keys($outputs) !== array_keys($generation->outputs)) {
            throw self::integrityFailure();
        }
        foreach ($generation->outputs as $slot=>$document) {
            $output = $outputs[$slot];
            if (!$output instanceof PreparedUpload || $output->size !== $document->size
                || $output->mimeType !== $document->mimeType || !hash_equals($document->sha256,$output->sha256)) {
                throw self::integrityFailure();
            }
        }
        // Check the source before reserving; the restrictive foreign key
        // then prevents native deletion during physical writes and promotion.
        if ($this->documents->find($generation->original->id) != $generation->original
            || $this->integrity->inspectReady($generation->original->id) !== RecoveryStatus::VERIFIED) {
            throw self::integrityFailure();
        }

        try {
            $this->generations->reserve($generation);
            foreach ($generation->outputs as $slot=>$document) {
                $written = $this->storage->write(StorageSpace::PRIVATE,$document->storageKey,$outputs[$slot]->stream());
                if ($written->size !== $document->size || !hash_equals($document->sha256,$written->sha256)) {
                    throw self::integrityFailure();
                }
            }
            // Re-read every physical object rather than trusting only the
            // write receipt. Until promotion all derivative rows are pending.
            if ($this->integrity->inspectReady($generation->original->id) !== RecoveryStatus::VERIFIED) {
                throw self::integrityFailure();
            }
            foreach ($generation->outputs as $document) {
                if ($this->integrity->inspectCreation($document->id) !== RecoveryStatus::VERIFIED) {
                    throw self::integrityFailure();
                }
            }
            $this->generations->promoteVerified($generation);
        } catch (\Throwable $error) {
            // No compensating deletes after an uncertain DB/filesystem write.
            throw new ImageGenerationCreationException($generation->id,$error);
        }
    }

    private static function integrityFailure(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.integrity');
    }
}
