<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Unit;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueBuilder;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;

class QueueBuilderTest extends TestCase
{
    public function testSettersAreFluent(): void
    {
        $builder = new QueueBuilder();

        $this->assertSame($builder, $builder
            ->setQueueName('q')
            ->setRouteKey('q')
            ->setExchange('')
            ->setExchangeType('')
            ->setConsumerTag('tag')
            ->setIsPassive(false)
            ->setIsDurable(true)
            ->setIsExclusive(false)
            ->setShouldAutoDelete(false)
            ->setArguments(['x-message-ttl' => ['I', 1000]]));
    }
}
