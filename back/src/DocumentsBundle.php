<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Image\ImageWorkerClient;
use SymSvel\Module\Documents\Image\ImageWorkerClientFactory;
use SymSvel\Module\Documents\Recovery\ImageGenerationRecovery;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StoragePathResolver;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Upload\UploadPreparer;

final class DocumentsBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->extension('framework', [
            'translator' => ['paths' => [__DIR__.'/translations']],
        ]);
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(DocumentRepository::class)->setAutowired(true);
        $builder->register(StoragePathResolver::class);
        $builder->register(LocalStorageOperator::class)->setAutowired(true)
            ->setArgument('$root', '%env(STORAGE_ROOT)%');
        $builder->setAlias(StorageOperatorInterface::class, LocalStorageOperator::class);
        // Empty or absent public URL selects the configured backend origin.
        foreach (['STORAGE_PUBLIC_URL', 'SYMSVEL_BACK_ORIGIN'] as $name) {
            if (!$builder->hasParameter('env('.$name.')')) {
                $builder->setParameter('env('.$name.')', '');
            }
        }
        $builder->register(StorageUrlResolver::class)->setAutowired(true)
            ->setArgument('$publicBaseUrl', '%env(STORAGE_PUBLIC_URL)%')
            ->setArgument('$backendOrigin', '%env(SYMSVEL_BACK_ORIGIN)%');
        $builder->register(UploadPreparer::class);
        $builder->register(DocumentService::class)->setAutowired(true);
        $builder->register(DocumentResponseFactory::class)->setAutowired(true);
        $builder->register(DocumentErrorTranslator::class)->setAutowired(true);
        $builder->register(DocumentRecovery::class)->setAutowired(true);

        // These private services are resolved only by a consumer that
        // explicitly needs image processing. No worker starts at boot.
        // Only a development kernel receives a local profile. Keep test and
        // production fail-closed. Explicit env values still pass through the factory.
        $development = $builder->hasParameter('kernel.environment')
            && $builder->getParameter('kernel.environment') === 'dev';
        $limits = [];
        foreach (ImageWorkerClientFactory::ENVIRONMENT as $key=>$name) {
            if (!$builder->hasParameter('env('.$name.')')) {
                $builder->setParameter('env('.$name.')', $development ? ImageWorkerClientFactory::DEVELOPMENT[$key] : '');
            }
            $limits[$key] = '%env('.$name.')%';
        }
        $builder->register(ImageWorkerClient::class)
            ->setFactory([ImageWorkerClientFactory::class,'create'])
            ->setArguments(['%env(STORAGE_ROOT)%',$limits]);
        $builder->register(ImageGenerationRepository::class)->setAutowired(true);
        $builder->register(ImageGenerationWriter::class)->setAutowired(true);
        $builder->register(ImageGenerationService::class)->setAutowired(true);
        $builder->register(ImageGenerationRecovery::class)->setAutowired(true);

        $builder->register(\SymSvel\Module\Documents\Image\Settings\ImagePolicyDefinitionProvider::class)
            ->addTag('symsvel.settings.definition_provider');
        $builder->register(\SymSvel\Module\Documents\Image\Settings\ImagePolicySettings::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Documents\Controller\BoImagePolicyController::class)->setAutowired(true)
            ->addTag('controller.service_arguments');
    }
}
