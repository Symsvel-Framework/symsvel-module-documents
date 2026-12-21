<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerManifest;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImageWorkerManifestTest extends TestCase
{
    public function testCanonicalBindingAndCompleteOutputSet(): void
    {
        $source = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',100,str_repeat('a',64));
        $policy = new ImagePolicy();
        $plan = ImageImportPlan::forImage($policy,3840,960,100,usage:ImageUsage::Cover);
        $job = 'documents-image-work-'.str_repeat('b',32);
        $outputs = ['cover'=>['size'=>50,'sha256'=>str_repeat('c',64),'mime'=>'image/png']];
        try {
            $json = ImageWorkerManifest::encode($job,$source,$policy,$plan,false,1000,$outputs);
            self::assertSame($outputs,ImageWorkerManifest::decode($json,$job,$source,$policy,$plan,false,1000));
            $data = json_decode($json,true,12,JSON_THROW_ON_ERROR);
            self::assertSame(1,$data['planVersion']);
            $changes = [
                array_replace($data,['planVersion'=>2]),
                array_diff_key($data,['planVersion'=>true]),
                array_replace($data,['job'=>'documents-image-work-'.str_repeat('d',32)]),
                array_replace($data,['source'=>array_replace($data['source'],['sha256'=>str_repeat('d',64)])]),
                array_replace($data,['policy'=>str_repeat('d',64)]),
                array_replace($data,['usage'=>'gallery']),
                array_replace($data,['confirmed'=>true]),
                array_replace($data,['maxOutputBytes'=>1001]),
                array_replace($data,['variants'=>['cover'=>['mode'=>'generate','width'=>1,'height'=>1]]]),
                array_replace($data,['outputs'=>[]]),
                array_replace($data,['outputs'=>$outputs+['modal'=>$outputs['cover']]]),
                array_replace_recursive($data,['outputs'=>['cover'=>['size'=>'50']]]),
                array_replace_recursive($data,['outputs'=>['cover'=>['size'=>1001]]]),
                array_replace_recursive($data,['outputs'=>['cover'=>['sha256'=>'wrong']]]),
                array_replace_recursive($data,['outputs'=>['cover'=>['mime'=>'image/jpeg']]]),
                $data+['unknown'=>true],
            ];
            $invalid = array_map(static fn(array $item):string=>json_encode($item,JSON_THROW_ON_ERROR),$changes);
            $invalid[] = '{"version":1,'.substr($json,1);
            $invalid[] = $json."\n";
            $invalid[] = substr($json,0,-1);
            $invalid[] = str_repeat(' ',4097);
            foreach ($invalid as $bytes) {
                try {
                    ImageWorkerManifest::decode($bytes,$job,$source,$policy,$plan,false,1000);
                    self::fail('Accepted invalid manifest');
                } catch (\RuntimeException $error) {
                    self::assertSame('documents.upload.image_worker_result_invalid',$error->getMessage());
                }
            }
        } finally {
            $source->close();
        }
    }

    public function testOriginalReferenceNeedsNoOutput(): void
    {
        $source = new PreparedUpload(tmpfile(),'fixture.png','image/png','png',100,str_repeat('a',64));
        try {
            $policy = new ImagePolicy();
            $plan = ImageImportPlan::forImage($policy,1200,300,100,usage:ImageUsage::Cover);
            $job = 'documents-image-work-'.str_repeat('b',32);
            $json = ImageWorkerManifest::encode($job,$source,$policy,$plan,false,1000,[]);
            self::assertSame([],ImageWorkerManifest::decode($json,$job,$source,$policy,$plan,false,1000));
        } finally {
            $source->close();
        }
    }
}
