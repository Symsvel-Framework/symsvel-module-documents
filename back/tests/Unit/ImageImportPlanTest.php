<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use Symfony\Component\Yaml\Yaml;

final class ImageImportPlanTest extends TestCase
{
    public function testSmallImageUsesOriginalForInsufficientPresetsOnly(): void
    {
        $plan = ImageImportPlan::forImage(new ImagePolicy(), 800, 600, 1024);
        self::assertSame([
            'thumbnail'=>['mode'=>'generate','width'=>160,'height'=>120],
            'list'=>['mode'=>'generate','width'=>480,'height'=>360],
            'cover'=>['mode'=>'original','width'=>800,'height'=>600],
            'modal'=>['mode'=>'original','width'=>800,'height'=>600],
        ], $plan->variants);
        self::assertSame(['cover','modal'], $plan->insufficient);
        self::assertTrue($plan->requiresConfirmation());
        $plan->assertConfirmed(true);
        $this->expectExceptionMessage('documents.upload.image_confirmation_required');
        $plan->assertConfirmed(false);
    }

    public function testDisabledAndExactSizePresetsDoNotGenerateOrWarn(): void
    {
        $presets = (new ImagePolicy())->presets;
        $presets['thumbnail'] = ['width'=>800,'height'=>600,'active'=>true];
        $presets['cover']['active'] = false;
        $presets['modal']['active'] = false;
        $policy = new ImagePolicy(presets:$presets);
        $plan = ImageImportPlan::forImage($policy, 800, 600, 1024);
        self::assertSame(['mode'=>'original','width'=>800,'height'=>600], $plan->variants['thumbnail']);
        self::assertSame(['mode'=>'disabled','width'=>0,'height'=>0], $plan->variants['cover']);
        self::assertSame(['mode'=>'disabled','width'=>0,'height'=>0], $plan->variants['modal']);
        self::assertFalse($plan->requiresConfirmation());
        $plan->assertConfirmed(false);
    }

    public function testPortraitAndWideImagesKeepProportionsWithoutUpscaling(): void
    {
        $portrait = ImageImportPlan::forImage(new ImagePolicy(), 2000, 3000, 1024);
        self::assertSame(['mode'=>'generate','width'=>600,'height'=>900], $portrait->variants['cover']);
        $wide = ImageImportPlan::forImage(new ImagePolicy(), 3000, 1000, 1024);
        self::assertSame(['mode'=>'generate','width'=>1600,'height'=>533], $wide->variants['cover']);
        self::assertSame(['modal'], $wide->insufficient);
        $narrow = ImageImportPlan::forImage(new ImagePolicy(), 1000, 3000, 1024);
        self::assertSame(['mode'=>'original','width'=>1000,'height'=>3000], $narrow->variants['cover']);
    }

    public function testHardLimitsAndStricterBusinessPolicy(): void
    {
        $policy = new ImagePolicy(maxWidth:2000,maxHeight:3000,maxBytes:5000);
        foreach ([
            [2001,1000,4000,null,'documents.upload.image_dimensions'],
            [1000,3001,4000,null,'documents.upload.image_dimensions'],
            [1000,1000,5001,null,'documents.upload.too_large'],
            [1000,1000,4000,3999,'documents.upload.too_large'],
            [0,1000,1,null,'documents.upload.invalid_image'],
        ] as [$width,$height,$bytes,$business,$key]) {
            try {
                ImageImportPlan::forImage($policy,$width,$height,$bytes,$business);
                self::fail('A hard limit must reject planning.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($key,$error->getMessage());
            }
        }
    }

    public function testInvalidConfigurationAndBilingualKeys(): void
    {
        $presets = (new ImagePolicy())->presets;
        $presets['thumbnail']['active'] = 'true';
        try {
            new ImagePolicy(presets:$presets);
            self::fail('Preset activation must be boolean.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('documents.upload.invalid_image_policy',$error->getMessage());
        }
        $root = dirname(__DIR__,2).'/src/translations/';
        $fr = Yaml::parseFile($root.'documents.fr.yaml');
        $en = Yaml::parseFile($root.'documents.en.yaml');
        foreach (['invalid_image_policy','invalid_image','image_dimensions','image_confirmation_required'] as $name) {
            $key = 'documents.upload.'.$name;
            self::assertNotEmpty($fr[$key] ?? null);
            self::assertNotEmpty($en[$key] ?? null);
        }
        self::assertSame(array_keys($fr),array_keys($en));
    }
}
