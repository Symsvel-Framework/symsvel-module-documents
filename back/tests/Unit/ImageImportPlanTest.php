<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use SymSvel\Module\Documents\Image\ImageUsage;
use Symfony\Component\Yaml\Yaml;

final class ImageImportPlanTest extends TestCase
{
    public function testHistoricalPlanVersionIsExplicitAndUnknownVersionsFailClosed(): void
    {
        $policy = new ImagePolicy();
        $gallery = ImageImportPlan::forImage($policy,3840,960,1024,version:1);
        self::assertSame(1,$gallery->version);
        self::assertSame([
            'thumbnail'=>['mode'=>'generate','width'=>160,'height'=>40],
            'list'=>['mode'=>'generate','width'=>480,'height'=>120],
            'cover'=>['mode'=>'generate','width'=>1600,'height'=>400],
            'modal'=>['mode'=>'original','width'=>3840,'height'=>960],
        ],$gallery->variants);
        self::assertSame(['modal'],$gallery->insufficient);
        $cover = ImageImportPlan::forImage($policy,3840,960,1024,usage:ImageUsage::Cover,version:1);
        self::assertSame(1,$cover->version);
        self::assertSame(['cover'=>['mode'=>'generate','width'=>1920,'height'=>480]],$cover->variants);
        self::assertSame([], $cover->insufficient);
        self::assertSame(ImageImportPlan::CURRENT_VERSION,ImageImportPlan::forImage($policy,3840,960,1024)->version);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.upload.invalid_image_policy');
        ImageImportPlan::forImage($policy,3840,960,1024,version:999);
    }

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

    public function testCoverUsageHasOneWidthBoundedOutputWithoutGalleryWarnings(): void
    {
        $presets = (new ImagePolicy())->presets;
        $presets['cover']['active'] = false;
        $policy = new ImagePolicy(presets: $presets);
        foreach ([
            [3840,960,1920,480,'generate'],
            [2560,800,1920,600,'generate'],
            [2400,1800,1920,1440,'generate'],
            [2400,3600,1920,2880,'generate'],
            [1200,300,1200,300,'original'],
            [1920,480,1920,480,'original'],
        ] as [$width,$height,$outWidth,$outHeight,$mode]) {
            $plan = ImageImportPlan::forImage($policy, $width, $height, 1024, usage: ImageUsage::Cover);
            self::assertSame(ImageUsage::Cover, $plan->usage);
            self::assertSame(['cover'=>['mode'=>$mode,'width'=>$outWidth,'height'=>$outHeight]], $plan->variants);
            self::assertFalse($plan->requiresConfirmation());
            $plan->assertConfirmed(false);
        }
        $gallery = ImageImportPlan::forImage($policy, 3840, 960, 1024);
        self::assertSame(ImageUsage::Gallery, $gallery->usage);
        self::assertSame(ImagePolicy::PRESETS, array_keys($gallery->variants));
        self::assertSame('disabled', $gallery->variants['cover']['mode']);
        $custom = ImageImportPlan::forImage(new ImagePolicy(coverMaxWidth: 1280), 2560, 800, 1024, usage: ImageUsage::Cover);
        self::assertSame(['mode'=>'generate','width'=>1280,'height'=>400], $custom->variants['cover']);
    }

    public function testPublicOriginalPlanEncodesOnlyOneOriginalReference(): void
    {
        $private = ImageImportPlan::forImage(new ImagePolicy(),1,1,100);
        $representation = $private->publicOriginalRepresentation(true);
        self::assertSame(['thumbnail'=>['mode'=>'generate','width'=>1,'height'=>1]],$representation->variants);
        self::assertSame([], $representation->insufficient);
        self::assertSame('original',$private->variants['thumbnail']['mode']);
        self::assertSame('original',$private->variants['modal']['mode']);
        self::assertSame(['thumbnail','list','cover','modal'],$private->insufficient);
        $cover = ImageImportPlan::forImage(new ImagePolicy(),1920,480,100,usage:ImageUsage::Cover);
        self::assertSame(['cover'=>['mode'=>'generate','width'=>1920,'height'=>480]],$cover->publicOriginalRepresentation(false)->variants);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('documents.upload.image_confirmation_required');
        $private->publicOriginalRepresentation(false);
    }

    public function testCoverDoesNotBypassHardImportLimits(): void
    {
        $this->expectExceptionMessage('documents.upload.image_dimensions');
        ImageImportPlan::forImage(new ImagePolicy(), 6001, 200, 1024, usage: ImageUsage::Cover);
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
