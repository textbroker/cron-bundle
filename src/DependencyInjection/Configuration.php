<?php

declare(strict_types=1);

namespace MH1\CronBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('mh1_cron');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('service')->defaultNull()->end()
                ->scalarNode('log_service')->defaultNull()->end()
                ->scalarNode('check_interval')->defaultValue(1000)->end()
                ->scalarNode('execution_time_zone')->defaultNull()->end()
                ->scalarNode('lock_prefix')->defaultValue('')->end()
                ->scalarNode('php_executable_path')->defaultNull()->end()
            ->end();

        return $treeBuilder;
    }
}
