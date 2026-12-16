<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Canonical complete result of a cooperative generation worker.
 * The caller must provide an independently established expected plan and
 * the trusted original/policy/limits. Never a publication authorization.
 */
final class ImageWorkerManifest
{
    public const MAX_BYTES = 4096;

    /**
     * @param array<string,array{size:int,sha256:string,mime:string}> $outputs
     */
    public static function encode(
        string $job,
        PreparedUpload $source,
        ImagePolicy $policy,
        ImageImportPlan $plan,
        bool $confirmed,
        int $maxOutputBytes,
        array $outputs,
    ): string {
        if (!preg_match('/\Adocuments-image-work-[a-f0-9]{32}\z/D', $job)
            || $source->size < 1 || !preg_match('/\A[a-f0-9]{64}\z/D', $source->sha256)
            || $maxOutputBytes < 1 || $maxOutputBytes > 256*1024*1024) {
            throw self::invalid();
        }
        $plan->assertConfirmed($confirmed);
        $mime = self::outputMime($source->mimeType);
        $expected = [];
        foreach ($plan->variants as $slot => $variant) {
            if ($variant['mode'] === 'generate') {
                $expected[] = $slot;
            }
        }
        if (array_keys($outputs) !== $expected) {
            throw self::invalid();
        }
        $canonical = [];
        foreach ($outputs as $slot => $metadata) {
            if (!is_array($metadata) || count($metadata) !== 3
                || !is_int($metadata['size'] ?? null) || $metadata['size'] < 1 || $metadata['size'] > $maxOutputBytes
                || !is_string($metadata['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $metadata['sha256'])
                || ($metadata['mime'] ?? null) !== $mime) {
                throw self::invalid();
            }
            $canonical[$slot] = ['size'=>$metadata['size'],'sha256'=>$metadata['sha256'],'mime'=>$mime];
        }
        $json = json_encode([
            'version'=>1,
            'planVersion'=>$plan->version,
            'job'=>$job,
            'source'=>['size'=>$source->size,'sha256'=>$source->sha256,'mime'=>$source->mimeType],
            'policy'=>hash('sha256', ImagePolicyCodec::encode($policy)),
            'usage'=>$plan->usage->value,
            'confirmed'=>$confirmed,
            'maxOutputBytes'=>$maxOutputBytes,
            'variants'=>$plan->variants,
            'insufficient'=>$plan->insufficient,
            'outputs'=>$canonical,
        ], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) {
            throw self::invalid();
        }
        return $json;
    }

    /** @return array<string,array{size:int,sha256:string,mime:string}> */
    public static function decode(
        string $json,
        string $job,
        PreparedUpload $source,
        ImagePolicy $policy,
        ImageImportPlan $expectedPlan,
        bool $confirmed,
        int $maxOutputBytes,
    ): array {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw self::invalid();
        }
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw self::invalid();
        }
        if (!is_array($data) || !is_array($data['outputs'] ?? null)) {
            throw self::invalid();
        }
        // Compare exact canonical bytes, including all expected fields.
        // Reject duplicate keys, additional fields, reordered or coerced
        // values, stale jobs and incomplete/extra generation slots.
        $canonical = self::encode($job, $source, $policy, $expectedPlan, $confirmed, $maxOutputBytes, $data['outputs']);
        if ($json !== $canonical) {
            throw self::invalid();
        }
        return $data['outputs'];
    }

    public static function outputMime(string $sourceMime): string
    {
        return match ($sourceMime) {
            'image/jpeg','image/png','image/webp','image/avif' => $sourceMime,
            'image/gif' => 'image/png',
            default => throw self::invalid(),
        };
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_result_invalid');
    }
}
