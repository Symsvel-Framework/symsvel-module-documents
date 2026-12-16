<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\UploadPolicy;
use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Trusted server-to-child parameters, never an HTTP request DTO.
 * Explicit limits are mandatory; no production defaults are selected here.
 */
final readonly class ImageWorkerRequest
{
    private function __construct(
        public ImagePolicy $policy,
        public ImageUsage $usage,
        public string $revision,
        public string $mode,
        public bool $confirmed,
        public string $fingerprint,
        public string $sourceMime,
        public int $sourceSize,
        public string $sourceSha256,
        public ImageDecodeBudget $budget,
        public ?int $businessMaxBytes,
        public int $maxOutputBytes,
        public LinuxImageWorkerLimits $limits,
    ) {}

    /** Build the same canonical request used by the child. No client data passthrough. */
    public static function encodeFor(
        PreparedUpload $source,
        ImagePolicy $policy,
        string $revision,
        ImageUsage $usage,
        ImageDecodeBudget $budget,
        LinuxImageWorkerLimits $limits,
        int $maxOutputBytes,
        ?int $businessMaxBytes,
        string $mode,
        bool $confirmed,
        string $fingerprint,
    ): string {
        $json = json_encode([
            'policy'=>ImagePolicyCodec::encode($policy),'usage'=>$usage->value,'revision'=>$revision,
            'mode'=>$mode,'confirmed'=>$confirmed,'fingerprint'=>$fingerprint,
            'sourceMime'=>$source->mimeType,'sourceSize'=>$source->size,'sourceSha256'=>$source->sha256,
            'maxPixels'=>$budget->maxPixels,'maxWorkingBytes'=>$budget->maxWorkingBytes,
            'businessMaxBytes'=>$businessMaxBytes,'maxOutputBytes'=>$maxOutputBytes,
            'addressSpaceBytes'=>$limits->addressSpaceBytes,'cpuSeconds'=>$limits->cpuSeconds,
            'wallSeconds'=>$limits->wallSeconds,'fileBytes'=>$limits->fileBytes,
        ], JSON_THROW_ON_ERROR);
        // Reject inconsistent server configuration before staging a workspace.
        self::decode($json);

        return $json;
    }

    public static function decode(string $json): self
    {
        if ($json === '' || strlen($json) > 8192) {
            throw self::invalid();
        }
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw self::invalid();
        }
        $keys = ['policy','usage','revision','mode','confirmed','fingerprint','sourceMime','sourceSize','sourceSha256',
            'maxPixels','maxWorkingBytes','businessMaxBytes','maxOutputBytes','addressSpaceBytes','cpuSeconds','wallSeconds','fileBytes'];
        if (!is_array($data) || array_keys($data) !== $keys
            || $json !== json_encode($data, JSON_THROW_ON_ERROR)
            || !is_string($data['policy']) || !is_string($data['usage']) || !is_string($data['revision'])
            || !is_string($data['mode']) || !is_bool($data['confirmed']) || !is_string($data['fingerprint'])
            || !is_string($data['sourceMime']) || !is_string($data['sourceSha256'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', $data['revision'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', $data['sourceSha256'])
            || !in_array($data['mode'], ['preflight','generate','public_original'], true)
            || ($data['mode'] === 'preflight'
                ? ($data['confirmed'] || $data['fingerprint'] !== '-')
                : !preg_match('/\A[a-f0-9]{64}\z/D', $data['fingerprint']))) {
            throw self::invalid();
        }
        foreach (['sourceSize','maxPixels','maxWorkingBytes','maxOutputBytes','addressSpaceBytes','cpuSeconds','wallSeconds','fileBytes'] as $name) {
            if (!is_int($data[$name]) || $data[$name] < 1) {
                throw self::invalid();
            }
        }
        if ($data['businessMaxBytes'] !== null && (!is_int($data['businessMaxBytes']) || $data['businessMaxBytes'] < 1)) {
            throw self::invalid();
        }
        $policy = ImagePolicyCodec::decode($data['policy']);
        $usage = ImageUsage::tryFrom($data['usage']);
        if ($usage === null || $data['policy'] !== ImagePolicyCodec::encode($policy)
            || $data['maxOutputBytes'] > 256*1024*1024
            || $data['sourceSize'] > min($policy->maxBytes, $data['businessMaxBytes'] ?? $policy->maxBytes)
            || $data['fileBytes'] < max($data['sourceSize'], $data['maxOutputBytes'], ImageWorkerManifest::MAX_BYTES)
            || $data['maxWorkingBytes'] > $data['addressSpaceBytes']
            || !in_array($data['sourceMime'], ['image/jpeg','image/png','image/gif','image/webp','image/avif'], true)) {
            throw self::invalid();
        }
        return new self(
            $policy, $usage, $data['revision'], $data['mode'], $data['confirmed'], $data['fingerprint'],
            $data['sourceMime'], $data['sourceSize'], $data['sourceSha256'],
            new ImageDecodeBudget($data['maxPixels'], $data['maxWorkingBytes']),
            $data['businessMaxBytes'], $data['maxOutputBytes'],
            new LinuxImageWorkerLimits($data['addressSpaceBytes'], $data['cpuSeconds'], $data['wallSeconds'], $data['fileBytes']),
        );
    }

    public function sourcePolicy(): UploadPolicy
    {
        return new UploadPolicy(
            min($this->policy->maxBytes, $this->businessMaxBytes ?? $this->policy->maxBytes),
            [$this->sourceMime=>substr($this->sourceMime, 6)],
        );
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_failed');
    }
}
