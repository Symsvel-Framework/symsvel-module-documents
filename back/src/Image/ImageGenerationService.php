<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * @internal Generate private derivatives of an existing immutable original.
 * Trusted caller rechecks business permission and owns the retained preflight.
 * Deployment-configured service; no HTTP endpoint or public projection.
 */
final readonly class ImageGenerationService
{
    public function __construct(
        private DocumentRepository $documents,
        private StorageOperatorInterface $storage,
        private ImageWorkerClient $worker,
        private ImageGenerationWriter $writer,
        private UploadPreparer $preparer = new UploadPreparer(),
    ) {}

    /**
     * Start a generation for an existing, business-authorized private
     * original. No warning: finish synchronously using the same snapshot.
     * Warning: return compact evidence, with no derivative reservation/write.
     * The consumer owns persistence of the confirmation and the original's
     * business lifecycle. Never expose the receipt itself to the browser.
     * If given, generationId is a server-retained attempt ID. An outstanding
     * warning creates no generation; the consumer retains the ID separately.
     */
    public function begin(
        string $originalId, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ?int $businessMaxBytes = null, ?string $generationId = null,
    ): ImageGeneration|ImageImportConfirmation {
        $this->documents->assertIndependentWrite();
        $this->writer->assertAvailableId($generationId);
        $original = $this->original($originalId);
        $source = $this->prepareOriginal($original,$policy,$businessMaxBytes);
        try {
            $report = $this->worker->preflight($source,$policy,$revision,$usage,$businessMaxBytes);
            if ($report->plan->requiresConfirmation()) {
                return ImageImportConfirmation::fromPreflight($originalId,$report);
            }
            return $this->generatePrepared($original,$source,$policy,$revision,$usage,$report,false,$businessMaxBytes,$generationId);
        } finally {
            $source->close();
        }
    }

    /**
     * Explicit continuation. The consumer must atomically claim the
     * server-retained receipt for the authenticated actor and exact business
     * target before this call, recheck permissions and handle replay/failure.
     * Reuse the attempt ID retained by the consumer, not a client-supplied ID.
     */
    public function confirm(
        string $originalId, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ImageImportConfirmation $receipt, bool $confirmed, ?int $businessMaxBytes = null,
        ?string $generationId = null,
    ): ImageGeneration {
        if (!$confirmed) {
            throw new \DomainException('documents.upload.image_confirmation_required');
        }
        $receipt->assertTarget($originalId,$usage);
        $this->documents->assertIndependentWrite();
        $this->writer->assertAvailableId($generationId);
        $original = $this->original($originalId);
        $source = $this->prepareOriginal($original,$policy,$businessMaxBytes);
        try {
            $report = $this->worker->restoreConfirmation($source,$policy,$revision,$usage,$receipt,$businessMaxBytes);
            return $this->generatePrepared($original,$source,$policy,$revision,$usage,$report,true,$businessMaxBytes,$generationId);
        } finally {
            $source->close();
        }
    }

    public function preflight(
        string $originalId, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ?int $businessMaxBytes = null,
    ): ImagePreflight {
        $original = $this->original($originalId);
        $source = $this->prepareOriginal($original,$policy,$businessMaxBytes);
        try {
            return $this->worker->preflight($source,$policy,$revision,$usage,$businessMaxBytes);
        } finally {
            $source->close();
        }
    }

    public function generate(
        string $originalId, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ImagePreflight $expected, bool $confirmed, ?int $businessMaxBytes = null,
    ): ImageGeneration {
        $this->documents->assertIndependentWrite();
        $original = $this->original($originalId);
        $source = $this->prepareOriginal($original,$policy,$businessMaxBytes);
        try {
            return $this->generatePrepared($original,$source,$policy,$revision,$usage,$expected,$confirmed,$businessMaxBytes);
        } finally {
            $source->close();
        }
    }

    /**
     * @internal Prepare a single original-size public candidate, still
     * private. Caller must load the exact ready generation from the native
     * repository, hold its business reference and own publication authority.
     * Never generate from current editable settings or browser dimensions.
     * Caller owns the returned snapshot; no persistence or public I/O here.
     */
    public function preparePublicOriginal(ImageGeneration $generation,?int $businessMaxBytes = null): PreparedUpload
    {
        $this->documents->assertIndependentWrite();
        $generation->plan->publicOriginalRepresentation($generation->confirmed);
        // Do not reinterpret a historical planning version if this worker
        // does not support it. Current v1 contract is unchanged.
        if ($generation->plan->version !== ImageImportPlan::CURRENT_VERSION) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        $original = $this->original($generation->original->id);
        if ($original != $generation->original) {
            throw new \RuntimeException('documents.lifecycle.integrity');
        }
        $source = $this->prepareOriginal($original,$generation->policy,$businessMaxBytes);
        try {
            return $this->worker->encodePublicOriginal(
                $source,$generation->policy,$generation->policyRevision,$generation->usage,
                $generation->width,$generation->height,$generation->confirmed,$businessMaxBytes,
            );
        } finally {
            $source->close();
        }
    }

    private function generatePrepared(
        Document $original, PreparedUpload $source, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ImagePreflight $expected, bool $confirmed, ?int $businessMaxBytes, ?string $generationId = null,
    ): ImageGeneration {
        $outputs = [];
        try {
            $outputs = $this->worker->generate($source,$policy,$revision,$usage,$expected,$confirmed,$businessMaxBytes);
            $generation = ImageGeneration::prepare(
                $original,$policy,$revision,$usage,$expected->width,$expected->height,$confirmed,$outputs,$generationId,
            );
            $this->writer->store($generation,$outputs);
            return $generation;
        } finally {
            foreach ($outputs as $output) {
                $output->close();
            }
        }
    }

    private function original(string $id): Document
    {
        $original = $this->documents->findImageOriginal($id) ?? throw new \RuntimeException('documents.lifecycle.not_found');
        if ($original->visibility !== DocumentVisibility::PRIVATE || $original->size < 1) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        ImageWorkerManifest::outputMime($original->mimeType);
        return $original;
    }

    private function prepareOriginal(Document $original, ImagePolicy $policy, ?int $businessMaxBytes): PreparedUpload
    {
        if ($original->size > min($policy->maxBytes,$businessMaxBytes ?? $policy->maxBytes)) {
            throw new \InvalidArgumentException('documents.upload.too_large');
        }
        $stream = $this->storage->openRead(StorageSpace::PRIVATE,$original->storageKey);
        try {
            $prepared = $this->preparer->prepareStream($stream,$original->originalName,
                new UploadPolicy($original->size,[$original->mimeType=>substr($original->mimeType,6)]));
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException('documents.lifecycle.integrity',0,$error);
        } finally {
            fclose($stream);
        }
        if ($prepared->size !== $original->size || $prepared->mimeType !== $original->mimeType
            || !hash_equals($original->sha256,$prepared->sha256)) {
            $prepared->close();
            throw new \RuntimeException('documents.lifecycle.integrity');
        }
        return $prepared;
    }
}
