<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** Trusted project-wide image policy; not a client-provided upload policy. */
final readonly class ImagePolicy
{
    public const PRESETS = ['thumbnail', 'list', 'cover', 'modal'];
    public const DEFAULT_COVER_MAX_WIDTH = 1920;

    /** @param array<string, array{width:int,height:int,active:bool}> $presets */
    public function __construct(
        public int $maxWidth = 6000,
        public int $maxHeight = 6000,
        public int $maxBytes = 10 * 1024 * 1024,
        public array $presets = [
            'thumbnail' => ['width'=>160,'height'=>160,'active'=>true],
            'list' => ['width'=>480,'height'=>360,'active'=>true],
            'cover' => ['width'=>1600,'height'=>900,'active'=>true],
            'modal' => ['width'=>1920,'height'=>1080,'active'=>true],
        ],
        public int $coverMaxWidth = self::DEFAULT_COVER_MAX_WIDTH,
    ) {
        // Explicit integer bounds keep planning arithmetic safe. Actual decode
        // memory/resource limits are a separate, mandatory generation gate.
        if ($maxWidth < 1 || $maxWidth > 32768 || $maxHeight < 1 || $maxHeight > 32768
            || $maxBytes < 1 || $maxBytes > 256 * 1024 * 1024
            || $coverMaxWidth < 1 || $coverMaxWidth > 32768
            || count($presets) !== count(self::PRESETS)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        foreach (self::PRESETS as $name) {
            $preset = $presets[$name] ?? null;
            if (!is_array($preset) || count($preset) !== 3
                || !is_int($preset['width'] ?? null) || !is_int($preset['height'] ?? null)
                || !is_bool($preset['active'] ?? null)
                || $preset['width'] < 1 || $preset['width'] > 32768
                || $preset['height'] < 1 || $preset['height'] > 32768) {
                throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
            }
        }
    }

    /** Exact, uncoerced policy representation for storage and administration. */
    public static function fromArray(array $data): self
    {
        if (count($data) !== 5
            || !is_int($data['coverMaxWidth'] ?? null)
            || !is_int($data['maxWidth'] ?? null)
            || !is_int($data['maxHeight'] ?? null)
            || !is_int($data['maxBytes'] ?? null)
            || !is_array($data['presets'] ?? null)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        // Normalize key order for stable serialization, without accepting
        // unknown keys or coercing strings, floats and booleans to integers.
        $policy = new self($data['maxWidth'], $data['maxHeight'], $data['maxBytes'], $data['presets'], $data['coverMaxWidth']);
        $presets = [];
        foreach (self::PRESETS as $name) {
            $preset = $policy->preset($name);
            $presets[$name] = ['width'=>$preset['width'], 'height'=>$preset['height'], 'active'=>$preset['active']];
        }

        return new self($policy->maxWidth, $policy->maxHeight, $policy->maxBytes, $presets, $policy->coverMaxWidth);
    }

    /** @return array{maxWidth:int,maxHeight:int,maxBytes:int,coverMaxWidth:int,presets:array<string,array{width:int,height:int,active:bool}>} */
    public function toArray(): array
    {
        $presets = [];
        foreach (self::PRESETS as $name) {
            $preset = $this->preset($name);
            $presets[$name] = ['width'=>$preset['width'], 'height'=>$preset['height'], 'active'=>$preset['active']];
        }
        return ['maxWidth'=>$this->maxWidth, 'maxHeight'=>$this->maxHeight, 'maxBytes'=>$this->maxBytes, 'coverMaxWidth'=>$this->coverMaxWidth, 'presets'=>$presets];
    }

    /** @return array{width:int,height:int,active:bool} */
    public function preset(string $name): array
    {
        return $this->presets[$name] ?? throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
    }
}
