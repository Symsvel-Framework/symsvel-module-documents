<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageImportConfirmation;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePreflight;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImagePreflightTest extends TestCase
{
    public function testCompactConfirmationRequiresCanonicalServerEvidence(): void
    {
        $source = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',100,str_repeat('a',64));
        try {
            $id = str_repeat('d',32);
            $report = ImagePreflight::forDimensions($source,new ImagePolicy(),str_repeat('c',64),
                new ImageDecodeBudget(4_000_000,128*1024*1024),1048576,ImageUsage::Gallery,3840,960);
            $receipt = ImageImportConfirmation::fromPreflight($id,$report);
            $json = $receipt->encode();
            self::assertLessThan(1024,strlen($json));
            $restored = ImageImportConfirmation::decode($json);
            self::assertEquals($receipt,$restored);
            $restored->assertTarget($id,ImageUsage::Gallery);
            $restored->assertReport($report);
            foreach ([
                $json.' ',
                str_replace('"version":1','"version":2',$json),
                str_replace('"width":3840','"width":"3840"',$json),
                str_replace('"modal"','"unexpected"',$json),
                str_replace('["modal"]','["modal","modal"]',$json),
                str_replace('["modal"]','[]',$json),
                str_repeat('x',1025),
            ] as $invalid) {
                try {
                    ImageImportConfirmation::decode($invalid);
                    self::fail('Expected invalid receipt.');
                } catch (\DomainException $error) {
                    self::assertSame('documents.upload.image_preflight_changed',$error->getMessage());
                }
            }
            $forged = ImageImportConfirmation::decode(str_replace('"modal"','"cover"',$json));
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('documents.upload.image_preflight_changed');
            $forged->assertReport($report);
        } finally {
            $source->close();
        }
    }

    public function testCanonicalBindingAndPurePlanReconstruction(): void
    {
        $source = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',100,str_repeat('a',64));
        $other = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',100,str_repeat('b',64));
        $policy = new ImagePolicy();
        $budget = new ImageDecodeBudget(4_000_000,128*1024*1024);
        $revision = str_repeat('c',64);
        $job = 'documents-image-work-'.str_repeat('d',32);
        try {
            $report = ImagePreflight::forDimensions($source,$policy,$revision,$budget,1048576,ImageUsage::Gallery,3840,960);
            $json = $report->encode($job);
            self::assertSame(1,json_decode($json,true,12,JSON_THROW_ON_ERROR)['preflight']['planVersion']);
            $decoded = ImagePreflight::decode($json,$job,$source,$policy,$revision,$budget,1048576,ImageUsage::Gallery);
            self::assertSame($report->fingerprint(),$decoded->fingerprint());
            self::assertSame(['modal'],$decoded->plan->insufficient);
            $decoded->assertCurrent($report->fingerprint());
            foreach ([
                $json.' ',
                str_replace('"planVersion":1','"planVersion":2',$json),
                str_replace('"planVersion":1,','',$json),
                str_replace('"version":1','"version":1,"version":1',$json),
                str_replace('"width":3840','"width":3800',$json),
                str_replace('"modal"','"extra"',$json),
                str_repeat('x',ImagePreflight::MAX_BYTES+1),
            ] as $invalid) {
                try {
                    ImagePreflight::decode($invalid,$job,$source,$policy,$revision,$budget,1048576,ImageUsage::Gallery);
                    self::fail('Expected invalid preflight.');
                } catch (\RuntimeException $error) {
                    self::assertSame('documents.upload.image_worker_result_invalid',$error->getMessage());
                }
            }
            $changed = ImagePreflight::forDimensions($other,$policy,$revision,$budget,1048576,ImageUsage::Gallery,3840,960);
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('documents.upload.image_preflight_changed');
            $changed->assertCurrent($report->fingerprint());
        } finally {
            $source->close();
            $other->close();
        }
    }
}
