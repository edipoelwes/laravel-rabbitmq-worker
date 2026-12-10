<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Feature;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityQueueConsumerAbstract;
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueProducer;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

class CommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->setPriorityConfig($this->defaultPriorityConfig([
            'remotes' => ['dasa' => ['queues' => [
                'high' => 'dasa_priority_high',
                'default' => 'dasa_priority_default',
                'low' => 'dasa_priority_low',
            ]]],
            'routes' => [
                'tipo_local' => ['priority' => 'low', 'consumer' => 'App\\Consumer'],
                'tipo_remoto' => ['priority' => 'high', 'remote' => 'dasa'],
            ],
        ]));
    }

    public function testProviderRegistersCommandsWithConfiguredPrefix(): void
    {
        $commands = Artisan::all();

        foreach (['meuapp_priority_high', 'meuapp_priority_default', 'meuapp_priority_low', 'rabbitmq:run', 'rabbitmq:priority-publish'] as $name) {
            $this->assertArrayHasKey($name, $commands);
        }

        $this->assertInstanceOf(PriorityQueueConsumerAbstract::class, $commands['meuapp_priority_high']);
        $this->assertSame('high', $commands['meuapp_priority_high']->getPriority());
    }

    public function testConfigIsMergedWithDefaults(): void
    {
        $this->assertNotEmpty(config('laravel-rabbitmq-worker.connections.host'));
        $this->assertSame(3, config('laravel-rabbitmq-worker.quorum.initial_group_size'));
    }

    public function testPublishInfersPriorityFromRoute(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->once())->method('produceRouted')->with('tipo_local', ['id' => 123]);
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'tipo_local', '--payload' => '{"id":123}'])
            ->expectsOutputToContain('meuapp_priority_low')
            ->assertExitCode(0);
    }

    public function testPublishWithCountUsesBatch(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->once())->method('produceRoutedBatch')
            ->with('tipo_local', [['ping_id' => 1], ['ping_id' => 1], ['ping_id' => 1]]);
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'tipo_local', '--count' => 3])
            ->assertExitCode(0);
    }

    public function testPublishPriorityOptionOverridesRoute(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->once())->method('producePriority')
            ->with('high', 'tipo_local', ['ping_id' => 1], [], null);
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'tipo_local', '--priority' => 'high'])
            ->assertExitCode(0);
    }

    public function testPublishToRemoteRoute(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->once())->method('produceRouted');
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'tipo_remoto'])
            ->expectsOutputToContain('dasa_priority_high')
            ->assertExitCode(0);
    }

    public function testPublishFailsForInvalidPayload(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->never())->method($this->anything());
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'tipo_local', '--payload' => 'nao-json'])
            ->assertExitCode(1);
    }

    public function testPublishFailsForUnmappedTypeWithoutPriority(): void
    {
        $producer = $this->createMock(QueueProducer::class);
        $producer->expects($this->never())->method($this->anything());
        $this->app->instance(QueueProducer::class, $producer);

        $this->artisan('rabbitmq:priority-publish', ['message_type' => 'desconhecido'])
            ->assertExitCode(1);
    }
}
