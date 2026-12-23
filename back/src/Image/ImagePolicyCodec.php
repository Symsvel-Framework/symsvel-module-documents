<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** One validated, canonical snapshot; no partial settings updates. */
final class ImagePolicyCodec
{
    private const MAX_JSON_BYTES = 4096;

    public static function encode(ImagePolicy $policy): string
    {
        return json_encode($policy->toArray(), JSON_THROW_ON_ERROR);
    }

    public static function decode(string $value): ImagePolicy
    {
        if ($value === '' || strlen($value) > self::MAX_JSON_BYTES) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        try {
            $data = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy', 0, $error);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }

        // Explicit compatibility for the exact previous persisted schema.
        // Do not repair malformed values or accept partial administrative PUTs.
        // The next successful CAS replacement writes the complete new schema.
        if (count($data) === 4 && !array_key_exists('coverMaxWidth', $data)
            && array_key_exists('maxWidth', $data) && array_key_exists('maxHeight', $data)
            && array_key_exists('maxBytes', $data) && array_key_exists('presets', $data)) {
            $data['coverMaxWidth'] = ImagePolicy::DEFAULT_COVER_MAX_WIDTH;
        }
        return ImagePolicy::fromArray($data);
    }
}
