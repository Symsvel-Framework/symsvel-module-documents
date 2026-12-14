<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image\Settings;

use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;

/** Native Settings owns persistence and synchronization of this parameter. */
final class ImagePolicyDefinitionProvider implements SettingDefinitionProviderInterface
{
    public const KEY = 'documents.image_policy';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: 'image_policy',
            label: 'documents.image_policy.label',
            group: 'documents',
            type: 'string',
            required: true,
            public: false,
            blocking: false,
            description: 'documents.image_policy.description',
            editable: false,
            moduleManaged: true,
            defaultValue: ImagePolicyCodec::encode(new ImagePolicy()),
        );
    }
}
