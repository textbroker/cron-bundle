<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use MH1\CronBundle\MH1CronBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * An application with the bundle, DoctrineBundle, and an SQLite database file and the lock files in the cache
 * directory, which the runner processes started by the tests share. Its bin/console is the one the runner starts the
 * jobs with.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    #[\Override]
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new MH1CronBundle();
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return __DIR__;
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return \dirname(__DIR__, 2) . '/var/cache/test-kernel/' . $this->environment;
    }

    #[\Override]
    public function getLogDir(): string
    {
        return \dirname(__DIR__, 2) . '/var/log/test-kernel';
    }

    /**
     * The kernel is configured in this class. In debug mode FrameworkBundle writes config/reference.php into the
     * config directory, which must not land in the test sources.
     */
    private function getConfigDir(): string
    {
        return $this->getCacheDir();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            // in the cache directory, so that the locks of the runner processes stay within this checkout
            'lock' => 'flock://%kernel.cache_dir%',
        ]);
        $container->extension('doctrine', [
            'dbal' => ['driver' => 'pdo_sqlite', 'path' => '%kernel.cache_dir%/cron.sqlite'],
            'orm' => [
                'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                'use_schema_editor_api' => true,
            ],
        ]);
        $container->extension('mh1_cron', [
            'check_interval' => 50,
            'execution_time_zone' => 'UTC',
            'php_executable_path' => \PHP_BINARY,
            // not empty, so that a service checking the lock without the prefix fails the stalled-job tests
            'lock_prefix' => 'test_',
        ]);

        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(SleepCommand::class)->autowire()->autoconfigure();
    }
}
