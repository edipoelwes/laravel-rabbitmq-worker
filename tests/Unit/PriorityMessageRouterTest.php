<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Tests\Unit;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityConsumerInterface;
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityMessageRouter;
use Edipoelwes\LaravelRabbitmqWorker\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

class PriorityMessageRouterTest extends TestCase
{
    private $channel;

    protected function setUp(): void
    {
        parent::setUp();

        RecordingConsumer::$processed = [];
        $this->channel = $this->createMock(AMQPChannel::class);
        $this->setPriorityConfig($this->defaultPriorityConfig([
            'routes' => [
                'tipo_ok' => ['priority' => 'default', 'consumer' => RecordingConsumer::class],
                'sem_process' => ['priority' => 'default', 'consumer' => \stdClass::class],
            ],
        ]));
    }

    private function message(?string $messageType): AMQPMessage
    {
        $properties = $messageType === null
            ? []
            : ['application_headers' => new AMQPTable(['message_type' => $messageType])];

        $message = new AMQPMessage('{"id":1}', $properties);
        $message->setChannel($this->channel);
        $message->setDeliveryTag(1);

        return $message;
    }

    public function testDispatchesToMappedConsumer(): void
    {
        $this->channel->expects($this->never())->method('basic_reject');
        $message = $this->message('tipo_ok');

        (new PriorityMessageRouter())->dispatch($message);

        $this->assertSame([$message], RecordingConsumer::$processed);
    }

    public function testRejectsWithoutRequeueWhenHeaderIsMissing(): void
    {
        $this->channel->expects($this->once())->method('basic_reject')->with(1, false);

        (new PriorityMessageRouter())->dispatch($this->message(null));

        $this->assertSame([], RecordingConsumer::$processed);
    }

    public function testRejectsWithoutRequeueWhenMessageTypeIsUnmapped(): void
    {
        $this->channel->expects($this->once())->method('basic_reject')->with(1, false);

        (new PriorityMessageRouter())->dispatch($this->message('desconhecido'));
    }

    public function testRejectsWithoutRequeueWhenConsumerHasNoProcessMethod(): void
    {
        $this->channel->expects($this->once())->method('basic_reject')->with(1, false);

        (new PriorityMessageRouter())->dispatch($this->message('sem_process'));
    }
}

class RecordingConsumer implements PriorityConsumerInterface
{
    public static $processed = [];

    public function process($message): void
    {
        self::$processed[] = $message;
    }
}
