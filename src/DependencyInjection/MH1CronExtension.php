<?php

declare(strict_types=1);

namespace MH1\CronBundle\DependencyInjection;

use MH1\CronBundle\Doctrine\UtcDateTimeType;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class MH1CronExtension extends Extension implements PrependExtensionInterface
{
    private const array PARAMETERS = [
        'service' => 'cronjob.service',
        'log_service' => 'cronjob.log.service',
        'check_interval' => 'cronjob.check_interval',
        'execution_time_zone' => 'cronjob.execution_time_zone',
        'lock_prefix' => 'cronjob.lock_prefix',
        'php_executable_path' => 'cronjob.php_executable_path',
    ];

    /**
     * @param array<array<string, mixed>> $configs
     */
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('parameters.yaml');
        $loader->load('services.yaml');

        /** @var array<string, string|int|null> $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        // an option left at null keeps the default from parameters.yaml
        foreach (self::PARAMETERS as $option => $parameter) {
            if (isset($config[$option])) {
                $container->setParameter($parameter, $config[$option]);
            }
        }
    }

    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $bundles = $container->getParameter('kernel.bundles');
        if (!\is_array($bundles) || !isset($bundles['DoctrineBundle'])) {
            return;
        }

        $container->prependExtensionConfig('doctrine', [
            'dbal' => [
                'types' => [
                    UuidType::NAME => UuidType::class,
                    UtcDateTimeType::NAME => UtcDateTimeType::class,
                ],
            ],
            'orm' => [
                'mappings' => [
                    'MH1CronBundle' => [
                        'type' => 'attribute',
                        'prefix' => 'MH1\CronBundle\Entity',
                        'dir' => __DIR__ . '/../Entity',
                        'is_bundle' => false,
                    ],
                ],
            ],
        ]);
    }
}
