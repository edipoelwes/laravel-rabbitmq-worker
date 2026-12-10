<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Unit;

use Edipoelwes\LaravelRabbitmqWorker\Services\RabbitMQ\RabbitMQService;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;
use ReflectionMethod;

/**
 * O construtor de RabbitMQ abre conexão com o broker, então a regra de
 * x-quorum-initial-group-size é exercitada direto pelo método privado.
 */
class QuorumArgumentsTest extends TestCase
{
    private function apply(array $arguments): array
    {
        $service = (new \ReflectionClass(RabbitMQService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(RabbitMQService::class, 'withQuorumInitialGroupSize');
        $method->setAccessible(true);

        return $method->invoke($service, $arguments);
    }

    public function testAddsGroupSizeToQuorumQueues(): void
    {
        $this->app['config']->set('laravel-rabbitmq-worker.quorum.initial_group_size', 3);

        $result = $this->apply(['x-queue-type' => ['S', 'quorum']]);

        $this->assertSame(['I', 3], $result['x-quorum-initial-group-size']);
    }

    public function testZeroOmitsTheArgument(): void
    {
        $this->app['config']->set('laravel-rabbitmq-worker.quorum.initial_group_size', 0);

        $this->assertArrayNotHasKey('x-quorum-initial-group-size', $this->apply(['x-queue-type' => ['S', 'quorum']]));
    }

    public function testNonQuorumQueuesAreUntouched(): void
    {
        $this->app['config']->set('laravel-rabbitmq-worker.quorum.initial_group_size', 3);

        $this->assertArrayNotHasKey('x-quorum-initial-group-size', $this->apply(['x-queue-type' => ['S', 'classic']]));
    }

    public function testExplicitValueTakesPrecedence(): void
    {
        $this->app['config']->set('laravel-rabbitmq-worker.quorum.initial_group_size', 3);

        $result = $this->apply([
            'x-queue-type' => ['S', 'quorum'],
            'x-quorum-initial-group-size' => ['I', 5],
        ]);

        $this->assertSame(['I', 5], $result['x-quorum-initial-group-size']);
    }
}
