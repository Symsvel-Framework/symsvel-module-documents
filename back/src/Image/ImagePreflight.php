<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Canonical preliminary plan from a cooperative bounded worker.
 * The fingerprint is NOT a credential or signature. Only compare against a
 * trusted server-retained preflight after rechecking actor/target permissions.
 * Native parsing and full raster validation remain in the worker.
 */
final readonly class ImagePreflight
{
    public const MAX_BYTES = 4096;

    private function __construct(
        public ImageImportPlan $plan,
        public int $width,
        public int $height,
        private array $payload,
    ) {}

    /** Pure reconstruction; dimensions MUST originate in the bounded worker. */
    public static function forDimensions(
        PreparedUpload $source,
        ImagePolicy $policy,
        string $policyRevision,
        ImageDecodeBudget $budget,
        int $maxOutputBytes,
        ImageUsage $usage,
        int $width,
        int $height,
        ?int $businessMaxBytes = null,
    ): self {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $policyRevision)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $source->sha256)
            || $maxOutputBytes < 1 || $maxOutputBytes > 256*1024*1024) {
            throw self::invalid();
        }
        // No decoder in the parent. Check technical arithmetic and rederive
        // all planned slots, but never trust geometry supplied by a browser.
        $plan = ImageImportPlan::forImage($policy, $width, $height, $source->size, $businessMaxBytes, $usage);
        $budget->assertFits(new ImageHeader($source->mimeType, $width, $height), $source->size, null);
        ImageWorkerManifest::outputMime($source->mimeType);

        return new self($plan, $width, $height, [
            'version'=>1,
            'planVersion'=>$plan->version,
            'source'=>['size'=>$source->size,'sha256'=>$source->sha256,'mime'=>$source->mimeType],
            'policy'=>hash('sha256', ImagePolicyCodec::encode($policy)),
            'policyRevision'=>$policyRevision,
            'maxPixels'=>$budget->maxPixels,
            'maxWorkingBytes'=>$budget->maxWorkingBytes,
            'businessMaxBytes'=>$businessMaxBytes,
            'maxOutputBytes'=>$maxOutputBytes,
            'usage'=>$usage->value,
            'width'=>$width,
            'height'=>$height,
            'variants'=>$plan->variants,
            'insufficient'=>$plan->insufficient,
        ]);
    }

    public function fingerprint(): string
    {
        // Exclude the transient directory ID: generation uses a new job.
        return hash('sha256', json_encode($this->payload, JSON_THROW_ON_ERROR));
    }

    public function assertCurrent(string $expected): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $expected) || !hash_equals($this->fingerprint(), $expected)) {
            throw new \DomainException('documents.upload.image_preflight_changed');
        }
    }

    public function encode(string $job): string
    {
        if (!preg_match('/\Adocuments-image-work-[a-f0-9]{32}\z/D', $job)) {
            throw self::invalid();
        }
        $json = json_encode(['job'=>$job,'preflight'=>$this->payload], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) {
            throw self::invalid();
        }
        return $json;
    }

    public static function decode(
        string $json,
        string $job,
        PreparedUpload $source,
        ImagePolicy $policy,
        string $policyRevision,
        ImageDecodeBudget $budget,
        int $maxOutputBytes,
        ImageUsage $usage,
        ?int $businessMaxBytes = null,
    ): self {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw self::invalid();
        }
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
            $payload = $data['preflight'] ?? null;
            if (!is_array($payload) || !is_int($payload['width'] ?? null) || !is_int($payload['height'] ?? null)) {
                throw self::invalid();
            }
            $report = self::forDimensions($source,$policy,$policyRevision,$budget,$maxOutputBytes,$usage,$payload['width'],$payload['height'],$businessMaxBytes);
            if ($json !== $report->encode($job)) {
                throw self::invalid();
            }
            return $report;
        } catch (\JsonException | \InvalidArgumentException | \DomainException $error) {
            throw self::invalid();
        }
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_result_invalid');
    }
}
