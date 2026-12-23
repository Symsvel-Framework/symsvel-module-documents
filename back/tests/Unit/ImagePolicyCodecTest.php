<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Documents\Image\ImageImportPlan;

final class ImagePolicyCodecTest extends TestCase
{
    public function testFullConfigurationRoundTripAndDeterministicOrder(): void
    {
        $data = (new ImagePolicy())->toArray();
        $data['maxWidth'] = 4500;
        $data['coverMaxWidth'] = 2048;
        $data['maxBytes'] = 5 * 1024 * 1024;
        $data['presets']['cover'] = ['active'=>false,'height'=>720,'width'=>1280];
        $data['presets'] = array_reverse($data['presets'], true);
        $policy = ImagePolicy::fromArray(array_reverse($data, true));
        $encoded = ImagePolicyCodec::encode($policy);
        $decoded = ImagePolicyCodec::decode($encoded);
        self::assertSame($encoded, ImagePolicyCodec::encode($decoded));
        self::assertSame(ImagePolicy::PRESETS, array_keys($decoded->presets));
        self::assertSame(['width'=>1280,'height'=>720,'active'=>false],$decoded->preset('cover'));
        self::assertSame(4500,$decoded->maxWidth);
        self::assertSame(2048,$decoded->coverMaxWidth);
        self::assertSame(5 * 1024 * 1024,$decoded->maxBytes);
    }

    public function testInvalidSnapshotsNeverFallBackToDefaultsOrCoerceTypes(): void
    {
        $base = (new ImagePolicy())->toArray();
        $invalid = [
            '',
            'null',
            '[]',
            '{',
            str_repeat(' ',4097),
            json_encode($base + ['unknown'=>true], JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['maxBytes'=>'1024']), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['maxHeight'=>true]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['maxWidth'=>0]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['coverMaxWidth'=>0]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['coverMaxWidth'=>32769]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['coverMaxWidth'=>'1920']), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['coverMaxWidth'=>null]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['maxWidth'=>32769]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($base,['presets'=>array_slice($base['presets'],0,3,true)]), JSON_THROW_ON_ERROR),
            json_encode(array_replace_recursive($base,['presets'=>['modal'=>['active'=>'false']]]), JSON_THROW_ON_ERROR),
            json_encode(array_replace_recursive($base,['presets'=>['cover'=>['width'=>1600.5]]]), JSON_THROW_ON_ERROR),
            json_encode(array_replace_recursive($base,['presets'=>['list'=>['unknown'=>0]]]), JSON_THROW_ON_ERROR),
        ];
        foreach ($invalid as $value) {
            try {
                ImagePolicyCodec::decode($value);
                self::fail('An invalid complete policy was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('documents.upload.invalid_image_policy',$error->getMessage());
            }
        }
    }

    public function testOnlyExactPreviousPersistedSchemaGetsNewDefault(): void
    {
        $legacy = (new ImagePolicy(maxWidth: 4500))->toArray();
        unset($legacy['coverMaxWidth']);
        $legacy['presets']['cover']['active'] = false;
        $decoded = ImagePolicyCodec::decode(json_encode($legacy, JSON_THROW_ON_ERROR));
        self::assertSame(4500, $decoded->maxWidth);
        self::assertSame(1920, $decoded->coverMaxWidth);
        self::assertSame($legacy['presets'], $decoded->presets);
        self::assertArrayHasKey('coverMaxWidth', json_decode(ImagePolicyCodec::encode($decoded), true, 8, JSON_THROW_ON_ERROR));

        // Public replacement must be complete, not silently apply defaults.
        $this->expectExceptionMessage('documents.upload.invalid_image_policy');
        ImagePolicy::fromArray($legacy);
    }

    public function testDisabledPresetsAndImportLimitsSurviveSerialization(): void
    {
        $data = (new ImagePolicy())->toArray();
        foreach (ImagePolicy::PRESETS as $name) {
            $data['presets'][$name]['active'] = false;
        }
        $policy = ImagePolicyCodec::decode(ImagePolicyCodec::encode(ImagePolicy::fromArray($data)));
        self::assertFalse(ImageImportPlan::forImage($policy,10,10,100)->requiresConfirmation());
        $this->expectException(\InvalidArgumentException::class);
        ImageImportPlan::forImage($policy,6001,10,100);
    }
}
