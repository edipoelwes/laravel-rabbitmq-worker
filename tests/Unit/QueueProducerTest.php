<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Unit;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityQueueTopology;
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueBuilder;
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueProducer;
use Edipoelwes\LaravelRabbitmqWorker\Services\RabbitMQ\RabbitMQService;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;
use InvalidArgumentException;

class QueueProducerTest extends TestCase
{
    private $service;
    private $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setPriorityConfig($this->defaultPriorityConfig([
            'remotes' => ['dasa' => [
                'queues' => [
                    'high' => 'dasa_priority_high',
                    'default' => 'dasa_priority_default',
                    'low' => 'dasa_priority_low',
                ],
            ]],
            'routes' => [
                'tipo_local' => ['priority' => 'low', 'consumer' => 'App\\Consumer'],
                'tipo_remoto' => ['priority' => 'high', 'remote' => 'dasa'],
                'sem_prioridade' => ['consumer' => 'App\\Consumer'],
            ],
        ]));

        $this->service = $this->createMock(RabbitMQService::class);
        $this->builder = $this->createMock(QueueBuilder::class);
        $this->builder->method('setQueueName')->willReturnSelf();
        $this->builder->method('setRouteKey')->willReturnSelf();
        $this->builder->method('setArguments')->willReturnSelf();
        $this->builder->method('getQueue')->willReturn($this->service);
    }

    private function producer(): QueueProducer
    {
        return new QueueProducer($this->builder, new PriorityQueueTopology());
    }

    public function testProducePublishesJsonToQueueAndClosesConnection(): void
    {
        $this->service->expects($this->once())->method('publishWithHeaders')->with('{"id":1}', []);
        $this->service->expects($this->once())->method('destruct');

        $this->producer()->produce('minha_fila', ['id' => 1]);
    }

    public function testProduceBatchPassesPayloadsAndHeaders(): void
    {
        $this->service->expects($this->once())->method('publishBatchWithHeaders')
            ->with([['id' => 1], ['id' => 2]], ['tenant' => 'x']);
        $this->service->expects($this->once())->method('destruct');

        $this->producer()->produceBatchWithHeaders('minha_fila', [['id' => 1], ['id' => 2]], ['tenant' => 'x']);
    }

    public function testProducePriorityTargetsPriorityQueueWithMessageTypeHeaderAndDlqArguments(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('meuapp_priority_low');
        $this->builder->expects($this->once())->method('setArguments')->with($this->equalTo([
            'x-dead-letter-exchange' => ['S', ''],
            'x-dead-letter-routing-key' => ['S', 'meuapp_priority_low.dlq'],
            'x-delivery-limit' => ['I', 3],
        ]));
        $this->service->expects($this->once())->method('publishWithHeaders')
            ->with('{"id":9}', ['message_type' => 'tipo_local']);

        $this->producer()->producePriority('low', 'tipo_local', ['id' => 9]);
    }

    public function testProducePriorityNullFallsBackToDefault(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('meuapp_priority_default');

        $this->producer()->producePriority(null, 'tipo_local', ['id' => 1]);
    }

    public function testProducePriorityRemoteTargetsRemoteQueue(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('dasa_priority_high');

        $this->producer()->producePriority('high', 'tipo_remoto', ['id' => 1], [], 'dasa');
    }

    public function testProduceRoutedInfersPriority(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('meuapp_priority_low');
        $this->service->expects($this->once())->method('publishWithHeaders')
            ->with('{"id":1}', ['message_type' => 'tipo_local']);

        $this->producer()->produceRouted('tipo_local', ['id' => 1]);
    }

    public function testProduceRoutedInfersRemote(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('dasa_priority_high');

        $this->producer()->produceRouted('tipo_remoto', ['id' => 1]);
    }

    public function testProduceRoutedBatchInfersPriority(): void
    {
        $this->builder->expects($this->once())->method('setQueueName')->with('meuapp_priority_low');
        $this->service->expects($this->once())->method('publishBatchWithHeaders')
            ->with([['id' => 1], ['id' => 2]], ['message_type' => 'tipo_local']);

        $this->producer()->produceRoutedBatch('tipo_local', [['id' => 1], ['id' => 2]]);
    }

    public function testProduceRoutedFailsFastForUnmappedMessageType(): void
    {
        $this->service->expects($this->never())->method('publishWithHeaders');
        $this->expectException(InvalidArgumentException::class);

        $this->producer()->produceRouted('desconhecido', ['id' => 1]);
    }

    public function testProduceRoutedFailsFastWhenRouteHasNoPriority(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->producer()->produceRouted('sem_prioridade', ['id' => 1]);
    }
}
