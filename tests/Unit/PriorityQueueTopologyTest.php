<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Unit;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityQueueTopology;
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueBuilder;
use Edipoelwes\LaravelRabbitmqWorker\Services\RabbitMQ\RabbitMQService;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;
use InvalidArgumentException;

class PriorityQueueTopologyTest extends TestCase
{
    private function topology(array $override = []): PriorityQueueTopology
    {
        $this->setPriorityConfig($this->defaultPriorityConfig($override));

        return new PriorityQueueTopology();
    }

    public function testQueueNameResolvesLocalQueues(): void
    {
        $topology = $this->topology();

        $this->assertSame('meuapp_priority_high', $topology->queueName('high'));
        $this->assertSame('meuapp_priority_default', $topology->queueName('default'));
        $this->assertSame('meuapp_priority_low', $topology->queueName('low'));
    }

    public function testQueueNameThrowsForUnmappedPriority(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->topology()->queueName('urgent');
    }

    public function testQueueNameResolvesRemoteNamespace(): void
    {
        $topology = $this->topology([
            'remotes' => ['dasa' => ['queues' => ['high' => 'dasa_priority_high']]],
        ]);

        $this->assertSame('dasa_priority_high', $topology->queueName('high', 'dasa'));
    }

    public function testQueueNameThrowsForUnknownRemote(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->topology()->queueName('high', 'inexistente');
    }

    public function testPriorityForMessageTypeReadsRoute(): void
    {
        $topology = $this->topology(['routes' => ['tipo_a' => ['priority' => 'low']]]);

        $this->assertSame('low', $topology->priorityForMessageType('tipo_a'));
    }

    public function testPriorityForMessageTypeUsesFallbackWhenUnmapped(): void
    {
        $this->assertSame('default', $this->topology()->priorityForMessageType('desconhecido'));
        $this->assertSame('high', $this->topology()->priorityForMessageType('desconhecido', 'high'));
    }

    public function testPriorityForMessageTypeThrowsWithoutFallback(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->topology()->priorityForMessageType('desconhecido', null);
    }

    public function testPriorityForMessageTypeRejectsInvalidPriority(): void
    {
        $topology = $this->topology(['routes' => ['tipo_a' => ['priority' => 'urgent']]]);

        $this->expectException(InvalidArgumentException::class);

        $topology->priorityForMessageType('tipo_a');
    }

    public function testRemoteForMessageType(): void
    {
        $topology = $this->topology([
            'remotes' => ['dasa' => ['queues' => ['high' => 'dasa_priority_high']]],
            'routes' => [
                'local' => ['priority' => 'low'],
                'externo' => ['priority' => 'high', 'remote' => 'dasa'],
                'quebrado' => ['priority' => 'high', 'remote' => 'nao_declarado'],
            ],
        ]);

        $this->assertNull($topology->remoteForMessageType('local'));
        $this->assertNull($topology->remoteForMessageType('sem_rota'));
        $this->assertSame('dasa', $topology->remoteForMessageType('externo'));

        $this->expectException(InvalidArgumentException::class);
        $topology->remoteForMessageType('quebrado');
    }

    public function testMainQueueDeadLetterArguments(): void
    {
        $args = $this->topology()->mainQueueDeadLetterArguments('high');

        $this->assertSame([
            'x-dead-letter-exchange' => ['S', ''],
            'x-dead-letter-routing-key' => ['S', 'meuapp_priority_high.dlq'],
            'x-delivery-limit' => ['I', 3],
        ], $args);
    }

    public function testDeadLetterCanBeDisabledGloballyOrPerPriority(): void
    {
        $topology = $this->topology([
            'dead_letter' => ['priorities' => ['low' => ['enabled' => false]]],
        ]);

        $this->assertSame([], $topology->mainQueueDeadLetterArguments('low'));
        $this->assertNotEmpty($topology->mainQueueDeadLetterArguments('high'));

        $topology = $this->topology(['dead_letter' => ['enabled' => false]]);
        $this->assertSame([], $topology->mainQueueDeadLetterArguments('high'));
    }

    public function testPerPriorityOverridesFallBackToGlobalValues(): void
    {
        $topology = $this->topology([
            'dead_letter' => [
                'suffix' => '.dead',
                'priorities' => ['default' => ['delivery_limit' => 5]],
            ],
        ]);

        $this->assertSame(5, $topology->deliveryLimit('default'));
        $this->assertSame(3, $topology->deliveryLimit('high'));
        $this->assertSame('meuapp_priority_default.dead', $topology->deadLetterQueueName('default'));
    }

    public function testRemoteDeadLetterArgumentsMirrorRemoteConfig(): void
    {
        $topology = $this->topology([
            'remotes' => ['dasa' => [
                'queues' => ['high' => 'dasa_priority_high'],
                'dead_letter' => ['enabled' => true, 'suffix' => '.dlq', 'delivery_limit' => 7],
            ]],
        ]);

        $args = $topology->mainQueueDeadLetterArguments('high', 'dasa');

        $this->assertSame(['S', 'dasa_priority_high.dlq'], $args['x-dead-letter-routing-key']);
        $this->assertSame(['I', 7], $args['x-delivery-limit']);
    }

    public function testDeadLetterQueueArgumentsUseConfiguredQueueType(): void
    {
        $topology = $this->topology(['dead_letter' => ['queue_type' => 'classic']]);

        $this->assertSame(['x-queue-type' => ['S', 'classic']], $topology->deadLetterQueueArguments('high'));
    }

    public function testEnsureDeadLetterQueueDeclaresDlq(): void
    {
        $topology = $this->topology();

        $queue = $this->createMock(RabbitMQService::class);
        $queue->expects($this->once())->method('queue_declare');
        $queue->expects($this->once())->method('destruct');

        $builder = $this->createMock(QueueBuilder::class);
        $builder->expects($this->once())->method('setQueueName')->with('meuapp_priority_high.dlq')->willReturnSelf();
        $builder->expects($this->once())->method('setRouteKey')->with('meuapp_priority_high.dlq')->willReturnSelf();
        $builder->expects($this->once())->method('setArguments')
            ->with(['x-queue-type' => ['S', 'quorum']])->willReturnSelf();
        $builder->method('getQueue')->willReturn($queue);

        $topology->ensureDeadLetterQueue('high', $builder);
    }

    public function testEnsureDeadLetterQueueIsNoopWhenDisabled(): void
    {
        $topology = $this->topology(['dead_letter' => ['enabled' => false]]);

        $builder = $this->createMock(QueueBuilder::class);
        $builder->expects($this->never())->method('getQueue');

        $topology->ensureDeadLetterQueue('high', $builder);
    }
}
