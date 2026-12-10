<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests;

use Edipoelwes\LaravelRabbitmqWorker\CommandServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [CommandServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('laravel-rabbitmq-worker.command_prefix', 'meuapp');
    }

    /**
     * Substitui o bloco `priority` inteiro (o mergeConfigFrom é raso).
     */
    protected function setPriorityConfig(array $priority): void
    {
        $this->app['config']->set('laravel-rabbitmq-worker.priority', $priority);
    }

    protected function defaultPriorityConfig(array $override = []): array
    {
        return array_replace_recursive([
            'queues' => [
                'high' => 'meuapp_priority_high',
                'default' => 'meuapp_priority_default',
                'low' => 'meuapp_priority_low',
            ],
            'dead_letter' => [
                'enabled' => true,
                'suffix' => '.dlq',
                'delivery_limit' => 3,
                'queue_type' => 'quorum',
                'priorities' => ['high' => [], 'default' => [], 'low' => []],
            ],
            'remotes' => [],
            'routes' => [],
        ], $override);
    }
}
