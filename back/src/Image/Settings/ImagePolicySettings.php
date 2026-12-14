<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image\Settings;

use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Settings\Service\SettingManager;

/** Internal persistence primitive; callers must enforce developer access. */
final readonly class ImagePolicySettings
{
    public function __construct(private SettingManager $settings)
    {
    }

    /** @return array{policy:ImagePolicy,revision:string} */
    public function snapshot(): array
    {
        return $this->decode($this->settings->currentSnapshot([ImagePolicyDefinitionProvider::KEY]));
    }

    /** @return array{policy:ImagePolicy,revision:string} */
    public function replace(ImagePolicy $policy, string $expectedRevision): array
    {
        return $this->decode($this->settings->replaceModuleManaged(
            ImagePolicyDefinitionProvider::KEY,
            ImagePolicyCodec::encode($policy),
            $expectedRevision,
        ));
    }

    /** @return array{policy:ImagePolicy,revision:string} */
    private function decode(array $snapshot): array
    {
        $value = $snapshot['values'][ImagePolicyDefinitionProvider::KEY];
        if (!is_string($value)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        return ['policy' => ImagePolicyCodec::decode($value), 'revision' => $snapshot['revision']];
    }
}
