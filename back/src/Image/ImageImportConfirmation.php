<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Compact server-retained evidence of an actual worker preflight.
 * NOT a browser token, authorization, idempotency key or business reservation.
 * The consuming module must retain it in its trusted actor/target-scoped
 * workflow, enforce expiry and single consumption, and reauthorize on use.
 */
final readonly class ImageImportConfirmation
{
    private const MAX_BYTES = 1024;

    /** @param list<string> $insufficient */
    private function __construct(
        public string $originalId,
        public ImageUsage $usage,
        public int $planVersion,
        public int $width,
        public int $height,
        public string $fingerprint,
        public array $insufficient,
    ) {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$originalId)
            || $planVersion < 1 || $planVersion > 32767
            || $width < 1 || $width > 32768 || $height < 1 || $height > 32768
            || !preg_match('/\A[a-f0-9]{64}\z/D',$fingerprint)
            || !array_is_list($insufficient) || $insufficient === [] || count($insufficient) > count(ImagePolicy::PRESETS)) {
            throw self::invalid();
        }
        foreach ($insufficient as $slot) {
            if (!is_string($slot) || !in_array($slot,ImagePolicy::PRESETS,true)) {
                throw self::invalid();
            }
        }
        if ($insufficient !== array_values(array_intersect(ImagePolicy::PRESETS,$insufficient))) {
            throw self::invalid();
        }
    }

    public static function fromPreflight(string $originalId, ImagePreflight $report): self
    {
        return new self($originalId,$report->plan->usage,$report->plan->version,
            $report->width,$report->height,$report->fingerprint(),$report->plan->insufficient);
    }

    /** Serialize only to trusted server-owned storage. */
    public function encode(): string
    {
        return json_encode([
            'version'=>1,'originalId'=>$this->originalId,'usage'=>$this->usage->value,
            'planVersion'=>$this->planVersion,'width'=>$this->width,'height'=>$this->height,
            'fingerprint'=>$this->fingerprint,'insufficient'=>$this->insufficient,
        ],JSON_THROW_ON_ERROR);
    }

    /** Deserialize trusted server-owned storage, never request JSON. */
    public static function decode(string $json): self
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw self::invalid();
        }
        try {
            $data = json_decode($json,true,8,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::invalid();
        }
        if (!is_array($data)
            || !is_string($data['originalId'] ?? null) || !is_string($data['usage'] ?? null)
            || !is_int($data['planVersion'] ?? null) || !is_int($data['width'] ?? null)
            || !is_int($data['height'] ?? null) || !is_string($data['fingerprint'] ?? null)
            || !is_array($data['insufficient'] ?? null)) {
            throw self::invalid();
        }
        $usage = ImageUsage::tryFrom($data['usage']) ?? throw self::invalid();
        $receipt = new self($data['originalId'],$usage,$data['planVersion'],$data['width'],
            $data['height'],$data['fingerprint'],$data['insufficient']);
        if ($receipt->encode() !== $json) {
            throw self::invalid();
        }
        return $receipt;
    }

    public function assertTarget(string $originalId, ImageUsage $usage): void
    {
        if ($originalId !== $this->originalId || $usage !== $this->usage
            || $this->planVersion !== ImageImportPlan::CURRENT_VERSION) {
            throw self::invalid();
        }
    }

    public function assertReport(ImagePreflight $report): void
    {
        $report->assertCurrent($this->fingerprint);
        if ($report->width !== $this->width || $report->height !== $this->height
            || $report->plan->version !== $this->planVersion || $report->plan->usage !== $this->usage
            || $report->plan->insufficient !== $this->insufficient) {
            throw self::invalid();
        }
    }

    private static function invalid(): \DomainException
    {
        return new \DomainException('documents.upload.image_preflight_changed');
    }
}
