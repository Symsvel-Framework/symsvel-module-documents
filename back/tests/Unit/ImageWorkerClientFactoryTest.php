<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageWorkerClientFactory;

final class ImageWorkerClientFactoryTest extends TestCase
{
    public function testMissingOrInvalidDeploymentLimitsNeverConstructWorker(): void
    {
        $valid = [
            'maxPixels'=>'4000000','maxWorkingBytes'=>'134217728',
            'maxOutputBytes'=>'1048576','addressSpaceBytes'=>'805306368',
            'cpuSeconds'=>'15','wallSeconds'=>'25','fileBytes'=>'16777216','timeoutSeconds'=>'30',
        ];
        $cases = [[],array_diff_key($valid,['cpuSeconds'=>true]),$valid+['unknown'=>'1']];
        foreach (array_keys($valid) as $name) {
            foreach (['','0','-1','1.5','1e3',' 1','01',str_repeat('9',40),1] as $invalid) {
                $cases[] = array_replace($valid,[$name=>$invalid]);
            }
        }
        foreach ($cases as $configuration) {
            try {
                ImageWorkerClientFactory::create('/nonexistent',$configuration);
                self::fail('Missing or invalid limits must fail before worker construction.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.upload.image_worker_limits_unavailable',$error->getMessage());
            }
        }
    }
}
