<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use SymSvel\Module\Documents\DocumentsBundle;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerClient;
use SymSvel\Module\Documents\Image\ImageWorkerClientFactory;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class LocalImageProfileTest extends TestCase
{
    public function testProfileIsRestrictedToDevelopmentAndPreservesOverrides(): void
    {
        self::assertSame(array_keys(ImageWorkerClientFactory::ENVIRONMENT), array_keys(ImageWorkerClientFactory::DEVELOPMENT));
        foreach (['prod','dev','test'] as $environment) {
            $builder = new ContainerBuilder();
            $builder->setParameter('kernel.environment', $environment);
            $builder->setParameter('env(SYMSVEL_IMAGE_CPU_SECONDS)', '4');
            $config = (new \ReflectionClass(ContainerConfigurator::class))->newInstanceWithoutConstructor();
            (new DocumentsBundle())->loadExtension([], $config, $builder);
            foreach (ImageWorkerClientFactory::ENVIRONMENT as $key => $name) {
                $expected = $environment === 'dev' ? ImageWorkerClientFactory::DEVELOPMENT[$key] : '';
                self::assertSame($key === 'cpuSeconds' ? '4' : $expected, $builder->getParameterBag()->all()['env('.$name.')']);
            }
        }
    }

    public function testRealGalleryAndCover(): void
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux','Darwin'], true)) self::markTestSkipped();
        $root = realpath(sys_get_temp_dir()).'/profile-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        foreach (['system','public','private'] as $space) mkdir($root.'/'.$space, 0700);
        $stream = tmpfile();
        $image = imagecreatetruecolor(2048, 1200);
        imagepng($image, $stream);
        unset($image);
        rewind($stream);
        $source = (new UploadPreparer())->prepareStream($stream, 'photo.png', new UploadPolicy(10485760, ['image/png'=>'png']));
        fclose($stream);
        // Use the real service definition and resolve all eight env references.
        // Isolate this test from the HTTP kernel and database-only services.
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'dev');
        $config = (new \ReflectionClass(ContainerConfigurator::class))->newInstanceWithoutConstructor();
        (new DocumentsBundle())->loadExtension([], $config, $builder);
        $definition = clone $builder->getDefinition(ImageWorkerClient::class);
        $definition->setArgument(0, $root)->setPublic(true);
        $isolated = new ContainerBuilder();
        foreach (ImageWorkerClientFactory::ENVIRONMENT as $name) {
            $parameter = 'env('.$name.')';
            $isolated->setParameter($parameter, $builder->getParameterBag()->all()[$parameter]);
        }
        $isolated->setDefinition(ImageWorkerClient::class, $definition);
        $isolated->compile(true);
        $client = $isolated->get(ImageWorkerClient::class);
        self::assertInstanceOf(ImageWorkerClient::class, $client);
        $client->qualify();
        $revision = str_repeat('a',64);
        $policy = new ImagePolicy();
        foreach ([ImageUsage::Gallery,ImageUsage::Cover] as $usage) {
            $report = $client->preflight($source,$policy,$revision,$usage);
            self::assertSame([2048,1200], [$report->width,$report->height]);
            $outputs = $client->generate($source,$policy,$revision,$usage,$report,true);
            self::assertNotEmpty($outputs);
            foreach ($outputs as $output) {
                self::assertGreaterThan(0, $output->size);
                $output->close();
            }
            self::assertSame([], glob($root.'/system/documents-image-work-*'));
        }
        $source->close();
        unlink($root.'/system/documents-image-processing.lock');
        foreach (['system','public','private'] as $space) rmdir($root.'/'.$space);
        rmdir($root);
    }
}
