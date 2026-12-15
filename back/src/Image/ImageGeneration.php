<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Upload\PreparedUpload;

/** @internal Immutable private generation metadata. No file or business mutation. */
final readonly class ImageGeneration
{
    public ImageImportPlan $plan;
    public \DateTimeImmutable $createdAt;

    /** @param array<string,Document> $outputs Generated slots only, in plan order. */
    public function __construct(
        public string $id,
        public Document $original,
        public ImagePolicy $policy,
        public string $policyRevision,
        public ImageUsage $usage,
        public int $width,
        public int $height,
        public bool $confirmed,
        public array $outputs,
        \DateTimeImmutable $createdAt,
        int $planVersion = ImageImportPlan::CURRENT_VERSION,
    ) {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)
            || !preg_match('/\A[a-f0-9]{64}\z/D',$policyRevision)
            || $original->visibility !== DocumentVisibility::PRIVATE) {
            throw self::invalid();
        }
        $mime = ImageWorkerManifest::outputMime($original->mimeType);
        $this->plan = ImageImportPlan::forImage($policy,$width,$height,$original->size,usage:$usage,version:$planVersion);
        $this->plan->assertConfirmed($confirmed);
        $expected = [];
        foreach ($this->plan->variants as $slot=>$variant) {
            if ($variant['mode'] === 'generate') {
                $expected[] = $slot;
            }
        }
        if (array_keys($outputs) !== $expected) {
            throw self::invalid();
        }
        $seen = [$original->id=>true];
        foreach ($outputs as $output) {
            if (!$output instanceof Document || isset($seen[$output->id])
                || $output->visibility !== DocumentVisibility::PRIVATE || $output->mimeType !== $mime
                || $output->size < 1 || $output->size > 256*1024*1024
                || $output->storageKey !== self::key($original->id,$id,$output->id,$mime)) {
                throw self::invalid();
            }
            $seen[$output->id] = true;
        }
        $utc = $createdAt->setTimezone(new \DateTimeZone('UTC'));
        $this->createdAt = $utc->setTime((int)$utc->format('H'),(int)$utc->format('i'),(int)$utc->format('s'));
    }

    /**
     * Build metadata from trusted, already collected worker outputs.
     * Caller must bind original/plan to the actual verified source bytes.
     * No writes, no transfer of ownership of PreparedUpload snapshots.
     * An explicit ID is a trusted consumer-owned attempt identifier,
     * allocated and retained before invoking the worker, never browser input.
     *
     * @param array<string,PreparedUpload> $outputs
     */
    public static function prepare(
        Document $original, ImagePolicy $policy, string $revision, ImageUsage $usage,
        int $width, int $height, bool $confirmed, array $outputs,
        ?string $generationId = null,
    ): self {
        $id = $generationId ?? bin2hex(random_bytes(16));
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw self::invalid();
        }
        $now = new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $documents = [];
        foreach ($outputs as $slot=>$output) {
            if (!$output instanceof PreparedUpload || !in_array($slot,ImagePolicy::PRESETS,true)) {
                throw self::invalid();
            }
            $documentId = bin2hex(random_bytes(16));
            $mime = $output->mimeType;
            $documents[$slot] = new Document(
                $documentId,$slot.'.'.substr($mime,6),self::key($original->id,$id,$documentId,$mime),
                $mime,$output->size,$output->sha256,DocumentVisibility::PRIVATE,$now,
            );
        }
        return new self($id,$original,$policy,$revision,$usage,$width,$height,$confirmed,$documents,$now);
    }

    /** Resolve a planned slot without copying the original. Disabled => null. */
    public function document(string $slot): ?Document
    {
        $variant = $this->plan->variants[$slot] ?? throw self::invalid();
        return match ($variant['mode']) {
            'generate'=>$this->outputs[$slot],
            'original'=>$this->original,
            'disabled'=>null,
        };
    }

    private static function key(string $source, string $generation, string $document, string $mime): string
    {
        return 'image-variants/'.$source.'/'.$generation.'/'.$document.'.'.substr($mime,6);
    }

    private static function invalid(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('documents.metadata.invalid');
    }
}
