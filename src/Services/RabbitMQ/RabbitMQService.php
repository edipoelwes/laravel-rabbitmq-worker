<?php

namespace Edipoelwes\LaravelRabbitmqWorker\Services\RabbitMQ;

use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Wire\AMQPTable;

class RabbitMQService extends RabbitMQ
{
    private $confirmsEnabled = false;

    public function __construct($queue, $routingKey, $exchange = '', $exchangeType = '', $consumerTag = null, $passive = false, $durable = true, $exclusive = false, $autoDelete = false, array $arguments = [])
    {
        parent::__construct($queue, $routingKey, $exchange, $exchangeType, $consumerTag, $passive, $durable, $exclusive, $autoDelete, $arguments);
    }

    public function publish(string $message)
    {
        $this->publishWithHeaders($message);
    }

    public function publishWithHeaders(string $message, array $headers = [])
    {
        $this->queue_declare();

        try {
            $this->enablePublisherConfirms();

            $msg = new AMQPMessage($message, $this->buildMessageProperties($headers));
            $this->channel->basic_publish($msg, $this->exchange, $this->routingKey);

            $this->waitForPublisherConfirms();
        } catch (\Throwable $th) {
            $this->handlePublishFailure(__METHOD__, $th);
        }
    }

    public function publishBatch(array $messages)
    {
        $this->publishBatchWithHeaders($messages);
    }

    public function publishBatchWithHeaders(array $messages, array $headers = [])
    {
        $this->queue_declare();

        try {
            $this->enablePublisherConfirms();

            foreach ($messages as $message) {
                $msg = new AMQPMessage(json_encode($message), $this->buildMessageProperties($headers));
                $this->channel->batch_basic_publish($msg, $this->exchange, $this->routingKey);
            }

            $this->channel->publish_batch();

            $this->waitForPublisherConfirms();
        } catch (\Throwable $th) {
            $this->handlePublishFailure(__METHOD__, $th);
        }
    }

    /**
     * Loga a falha de publicação e, por padrão, relança a exceção original para
     * que o chamador não siga adiante (ex.: dar ack na mensagem original) como
     * se a publicação tivesse dado certo. Para manter o comportamento antigo
     * (apenas logar), defina RABBITMQ_THROW_ON_PUBLISH_FAILURE=false.
     */
    private function handlePublishFailure(string $method, \Throwable $th): void
    {
        Log::error($method, [
            'context' => $th->getMessage(),
            'queue' => $this->queue,
            'exchange' => $this->exchange,
            'routing_key' => $this->routingKey,
        ]);

        if (config('laravel-rabbitmq-worker.throw_on_publish_failure', true)) {
            throw $th;
        }
    }

    /**
     * Ativa publisher confirms no canal (idempotente por canal) e faz o nack do
     * broker virar exceção em vez de ser ignorado silenciosamente.
     */
    private function enablePublisherConfirms(): void
    {
        if ($this->confirmsEnabled || !config('laravel-rabbitmq-worker.publisher_confirms', true)) {
            return;
        }

        $this->channel->set_nack_handler(function (AMQPMessage $message) {
            throw new AMQPRuntimeException('Broker nack\'ed the published message (queue: ' . $this->queue . ').');
        });
        $this->channel->confirm_select();
        $this->confirmsEnabled = true;
    }

    private function waitForPublisherConfirms(): void
    {
        if (!$this->confirmsEnabled) {
            return;
        }

        $this->channel->wait_for_pending_acks(
            (float) config('laravel-rabbitmq-worker.publisher_confirm_timeout', 5.0)
        );
    }

    public function publishRpc(string $message, int $timeout = 15)
    {
        list($queue_name) = $this->queue_declare_rpc();

        $this->channel->basic_consume(
            $queue_name,
            '',
            false,
            true,
            false,
            false,
            array(
                $this,
                'onResponse'
            )
        );

        $msg = new AMQPMessage(
            $message,
            array(
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_NON_PERSISTENT,
                'content_type' => 'application/json',
                'reply_to' => $queue_name,
                'correlation_id' => $this->correlation_id
            )
        );

        $this->channel->basic_publish($msg, '', $this->queue);

        try {
            while (!$this->response) {
                $this->channel->wait(null, false, $timeout);
            }
        } catch (AMQPTimeoutException $e) {
            $this->response = null;
        }

        return $this->response;
    }

    public function consume(callable $callback, ?int $timeout = null)
    {
        $this->queue_declare();
        $this->channel->basic_qos(null, 1, false);
        $this->channel->basic_consume($this->queue, $this->consumerTag, false, false, false, false, $callback);

        try {
            if ($timeout) {
                while ($this->channel->is_consuming())
                    $this->channel->wait(null, false, $timeout);
            } else {
                $this->channel->consume();
            }
        } catch (\Throwable $th) {
            Log::warning(__METHOD__ . ' ' . __LINE__,  ['context' => $th->getMessage()]);
        }
    }

    private function buildMessageProperties(array $headers = []): array
    {
        $properties = [
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ];

        if (!empty($headers)) {
            $properties['application_headers'] = new AMQPTable($headers);
        }

        return $properties;
    }
}
