<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\Documents\Persistence\DocumentRepository;

final class DocumentsBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(DocumentRepository::class)->setAutowired(true);
    }
}
