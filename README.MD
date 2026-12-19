# laravel-rabbitmq-worker

Pacote Laravel para publicar e consumir mensagens do RabbitMQ sobre o [php-amqplib](https://github.com/php-amqplib/php-amqplib). Entrega:

- `RabbitMQService`: publisher/consumer de baixo nível (incluindo RPC);
- `QueueConsumerAbstract`: base para criar workers como commands Artisan;
- **Filas por prioridade** (`high` / `default` / `low`) com roteamento por `message_type`, DLQ automática e publicação em filas de outros sistemas;
- `rabbitmq:run`: sobe vários workers em paralelo;
- `rabbitmq:priority-publish`: publica mensagens de teste pela linha de comando.

## Sumário

- [Compatibilidade](#compatibilidade)
- [Instalação](#instalação)
- [Configuração](#configuração)
- [Publicando mensagens](#publicando-mensagens)
- [Consumindo mensagens](#consumindo-mensagens)
- [Argumentos de fila (TTL, DLQ, quorum)](#argumentos-de-fila-ttl-dlq-quorum)
- [RPC](#rpc)
- [Filas por prioridade](#filas-por-prioridade)
- [Rodando os workers](#rodando-os-workers)
- [Testes](#testes)

## Compatibilidade

| Laravel          | PHP       |
|------------------|-----------|
| 6.x – 8.x        | 7.4 – 8.x |
| 9.x, 10.x        | 8.0 – 8.x |
| 11.x             | 8.2+      |
| 12.x             | 8.2+      |
| 13.x             | 8.3+      |

O pacote exige `php: ^7.4|^8.0` e `illuminate/support|console: ^6.0 … ^13.0`; o piso de PHP de cada versão do Laravel vem das próprias dependências `illuminate/*`. Requer `php-amqplib/php-amqplib ^3.6`.

## Instalação

```bash
composer require edipoelwes/laravel-rabbitmq-worker
```

O service provider (`CommandServiceProvider`) é registrado por auto-discovery. Publique o arquivo de configuração:

```bash
php artisan vendor:publish --provider="Edipoelwes\LaravelRabbitmqWorker\CommandServiceProvider"
```

Isso cria `config/laravel-rabbitmq-worker.php`.

## Configuração

### Conexão (`.env`)

```dotenv
RABBITMQ_HOST=localhost
RABBITMQ_PORT=5672
RABBITMQ_LOGIN=guest
RABBITMQ_PASSWORD=guest
RABBITMQ_VHOST=/
```

Há também `RABBITMQ_HEARTBEAT` (30), `RABBITMQ_CONNECTION_TIMEOUT` (3.0), `RABBITMQ_READ_WRITE_TIMEOUT` (3.0), `RABBITMQ_KEEPALIVE`, `RABBITMQ_LOCALE`, `RABBITMQ_LOGIN_METHOD` etc. — veja `config/laravel-rabbitmq-worker.php`.

Se você usa `config:cache`, rode `php artisan config:cache` de novo depois de alterar o `.env` ou o config.

### Outras chaves

| Chave | Env | Padrão | Para que serve |
|---|---|---|---|
| `command_prefix` | `RABBITMQ_COMMAND_PREFIX` | `rabbitmq` | Prefixo dos commands de prioridade (`<prefix>_priority_high` …) |
| `quorum.initial_group_size` | `RABBITMQ_QUORUM_INITIAL_GROUP_SIZE` | `3` | Réplicas iniciais das filas quorum (`0` não envia o argumento) |
| `priority.*` | — | ver abaixo | Filas por prioridade, DLQ, remotes e rotas |

> **Atenção:** o `mergeConfigFrom` do Laravel é raso. Se você sobrescrever a chave `priority` no seu config publicado, defina o bloco **inteiro** (`queues`, `dead_letter`, `remotes`, `routes`).

## Publicando mensagens

### `QueueProducer` (recomendado)

Resolva pelo container (ele recebe `QueueBuilder` e `PriorityQueueTopology` por injeção):

```php
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueProducer;

$producer = app(QueueProducer::class);

// Uma mensagem (o payload é serializado com json_encode)
$producer->produce('minha_fila', ['id' => 123]);

// Várias mensagens em lote
$producer->produceBatch('minha_fila', [['id' => 1], ['id' => 2]]);

// Com headers AMQP (application_headers) — metadados da mensagem
$producer->produceWithHeaders('minha_fila', ['id' => 123], ['tenant' => 'acme']);
$producer->produceBatchWithHeaders('minha_fila', $payloads, ['tenant' => 'acme']);
```

O último parâmetro de todos os métodos (`$arguments`) é opcional e define os **argumentos da fila** (TTL, DLQ…). Eles precisam ser idênticos aos usados pelo consumer, senão o broker responde `PRECONDITION_FAILED`.

> **Headers ≠ arguments.** `headers` descrevem a *mensagem* (`message_type`, tenant, trace…). `arguments` configuram a *fila* (`x-message-ttl`, DLQ, quorum…). Não misture.

Para publicar por prioridade, veja [Filas por prioridade](#filas-por-prioridade).

### `RabbitMQService` (baixo nível)

```php
use Edipoelwes\LaravelRabbitmqWorker\Services\RabbitMQ\RabbitMQService;

$service = new RabbitMQService(
    'queue',       // fila
    'route-key',   // routing key
    '',            // exchange ('' = default)
    '',            // tipo do exchange
    '',            // consumer tag
    false,         // passive
    true,          // durable
    false,         // exclusive
    false,         // auto delete
    []             // arguments (opcional)
);

$service->publish('texto da mensagem');
$service->publishWithHeaders(json_encode(['id' => 1]), ['message_type' => 'meu_tipo']);
$service->publishBatch([['id' => 1], ['id' => 2]]);
$service->publishBatchWithHeaders([['id' => 1]], ['message_type' => 'meu_tipo']);

$service->destruct(); // sempre feche a conexão
```

As filas são declaradas como `quorum` por padrão (`x-queue-type: quorum`). Falhas de publicação (nack do broker, timeout de confirmação, canal/conexão caída) são logadas com `Log::error` **e a exceção original é relançada** — o chamador (ex.: consumer que republica e depois dá `ack`) não deve seguir adiante. `QueueProducer` fecha a conexão em `finally`. O publish usa *publisher confirms* (`RABBITMQ_PUBLISHER_CONFIRMS`, timeout `RABBITMQ_PUBLISHER_CONFIRM_TIMEOUT`=5s). Para o comportamento legado (só logar), use `RABBITMQ_THROW_ON_PUBLISH_FAILURE=false`.

### `QueueBuilder`

Monta um `RabbitMQService` de forma fluente:

```php
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueBuilder;

$queue = (new QueueBuilder())
    ->setQueueName('queue')
    ->setRouteKey('route-key')
    ->setIsDurable(true)
    ->setArguments(['x-message-ttl' => ['I', 15000]])
    ->getQueue();

$queue->publish('olá');
$queue->destruct();
```

Setters disponíveis: `setQueueName`, `setRouteKey`, `setExchange`, `setExchangeType`, `setConsumerTag`, `setIsPassive`, `setIsDurable`, `setIsExclusive`, `setShouldAutoDelete`, `setArguments`.

## Consumindo mensagens

### Opção 1 — Estender `QueueConsumerAbstract` (recomendado)

O worker é um command Artisan comum:

```php
<?php

namespace App\Console\Commands;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueConsumerAbstract;
use Illuminate\Support\Facades\Log;

class ConsumeHello extends QueueConsumerAbstract
{
    protected $signature = 'hello-command';

    protected string $queueName = 'hello';

    protected string $routeKey = 'hello';

    protected string $consumerTag = 'hello-worker';

    public function process($message): void
    {
        $data = json_decode($message->body, true);

        Log::info('recebido', $data);

        $message->ack();
    }
}
```

Registre o command normalmente (no Laravel 11+ ele é descoberto em `app/Console/Commands`) e rode:

```bash
php artisan hello-command
```

Propriedades que você pode sobrescrever: `$queueName`, `$routeKey`, `$exchange`, `$exchangeType`, `$consumerTag`, `$isPassive`, `$isDurable`, `$isExclusive`, `$shouldAutoDelete`, `$arguments`.

Dentro de `process()` **você decide o destino da mensagem**:

| Chamada | Efeito |
|---|---|
| `$message->ack()` | Concluída, sai da fila |
| `$message->nack(true)` | Reentrega na mesma fila (falha transitória) |
| `$message->reject(false)` | Não reentrega; vai para a DLQ se houver |

O worker consome com `prefetch = 1` (uma mensagem por vez).

**DLQ automática.** Se `$arguments` tiver `x-dead-letter-exchange = ''` e `x-dead-letter-routing-key`, a lib cria essa fila de destino antes do consumo (declarar a fila principal com `x-dead-letter-*` *não* cria a DLQ, e sem ela o broker descarta as mensagens em silêncio). Para desligar, use `protected bool $ensureDeadLetterFromArguments = false;`. Se a DLQ não for quorum, sobrescreva `$deadLetterQueueArguments`.

### Opção 2 — Callback com `RabbitMQService`

```php
$service = new RabbitMQService('queue', 'route-key');

$service->consume(function ($msg) {
    // $msg->body
    $msg->ack();
});

$service->destruct();
```

`consume($callback, $timeout = null)` bloqueia indefinidamente; com `$timeout` (segundos) ele espera esse tempo por mensagem.

## Argumentos de fila (TTL, DLQ, quorum)

Cada argumento usa a notação AMQP `'nome' => ['tipo', valor]`, com `'S'` para string e `'I'` para inteiro.

```php
protected array $arguments = [
    'x-message-ttl'             => ['I', 15000],              // TTL em ms
    'x-dead-letter-exchange'    => ['S', ''],                 // DLX (exchange default)
    'x-dead-letter-routing-key' => ['S', 'hello.dlq'],        // fila da DLQ
    'x-delivery-limit'          => ['I', 3],                  // 3 reentregas; na 4ª vai para a DLQ
];
```

Funciona do mesmo jeito em `RabbitMQService` (10º parâmetro), `QueueBuilder::setArguments()` e `QueueProducer::produce*($queue, $payload, $arguments)`.

- Os argumentos que você passa são **mesclados** com o padrão `x-queue-type: quorum` no construtor do `RabbitMQService`. Para outro tipo, informe o seu `x-queue-type`.
- Em `QueueBuilder::setArguments()` o array é **substituído** (não mesclado) — o que você passa é o que vai ao `RabbitMQService`.

### Replicação de filas quorum

Sempre que a fila final é `quorum`, a lib envia `x-quorum-initial-group-size` com o valor de `quorum.initial_group_size` (padrão `3`):

```dotenv
RABBITMQ_QUORUM_INITIAL_GROUP_SIZE=3   # 0 = não enviar o argumento
```

- Só vale **na criação** da fila. Filas já existentes mantêm os membros atuais — aumente com `rabbitmq-queues grow <nó> all` ou recrie a fila.
- Com 3 réplicas a fila tolera 1 nó fora; com 1 réplica ela some quando o nó cai.
- Um `x-quorum-initial-group-size` passado explicitamente nos seus `arguments` tem precedência sobre o config.

## RPC

Para RPC use `durable = false` e `auto_delete = true`.

**Servidor (consumer):**

```php
use PhpAmqpLib\Message\AMQPMessage;

$service = new RabbitMQService('rpc_queue', 'rpc_queue', '', '', 'rpc_queue', false, false, false, true);

$service->consume(function ($req) {
    $response = new AMQPMessage(
        'resposta',
        ['correlation_id' => $req->get('correlation_id')]
    );

    $req->getChannel()->basic_publish($response, '', $req->get('reply_to'));
    $req->ack();
});

$service->destruct();
```

**Cliente (publisher):**

```php
$service = new RabbitMQService('rpc_queue', 'rpc_queue', '', '', 'rpc_queue', false, false, false, true);

$response = $service->publishRpc('pergunta', 15); // timeout em segundos (padrão 15)
// $response é o corpo da resposta, ou null se estourou o timeout

$service->destruct();
```

## Filas por prioridade

Em vez de uma fila por ação, o app usa **3 filas físicas** (`high`, `default`, `low`). Cada mensagem leva o header AMQP `message_type`, e o `PriorityMessageRouter` entrega a mensagem ao consumer mapeado em `priority.routes`. Cada fila ganha uma DLQ irmã (`<fila>.dlq`).

```
produceRouted('meu_tipo', $payload)
        │  (prioridade vem de priority.routes.meu_tipo.priority)
        ▼
 meuapp_priority_low  ──(header message_type)──►  PriorityMessageRouter ──► MeuConsumer::process()
        │ reject(false) / estouro de x-delivery-limit
        ▼
 meuapp_priority_low.dlq
```

### 1. Configure

No `config/laravel-rabbitmq-worker.php` (lembre: defina o bloco `priority` completo):

```php
'command_prefix' => env('RABBITMQ_COMMAND_PREFIX', 'meuapp'),

'priority' => [
    'queues' => [
        'high'    => env('RABBITMQ_PRIORITY_QUEUE_HIGH', 'meuapp_priority_high'),
        'default' => env('RABBITMQ_PRIORITY_QUEUE_DEFAULT', 'meuapp_priority_default'),
        'low'     => env('RABBITMQ_PRIORITY_QUEUE_LOW', 'meuapp_priority_low'),
    ],

    'dead_letter' => [
        'enabled'        => env('RABBITMQ_PRIORITY_DLQ_ENABLED', true),
        'suffix'         => env('RABBITMQ_PRIORITY_DLQ_SUFFIX', '.dlq'),
        'delivery_limit' => (int) env('RABBITMQ_PRIORITY_DELIVERY_LIMIT', 3),
        'queue_type'     => env('RABBITMQ_PRIORITY_DLQ_QUEUE_TYPE', 'quorum'),
        'priorities'     => ['high' => [], 'default' => [], 'low' => []],
    ],

    'remotes' => [],

    'routes' => [
        'meu_tipo' => [
            'priority' => 'default',                       // high | default | low
            'consumer' => \App\Consumers\MeuConsumer::class,
        ],
    ],
],
```

```dotenv
RABBITMQ_COMMAND_PREFIX=meuapp
```

### 2. Crie o consumer da ação

Implemente `PriorityConsumerInterface`. A classe é resolvida pelo container (aceita injeção de dependência):

```php
namespace App\Consumers;

use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityConsumerInterface;

class MeuConsumer implements PriorityConsumerInterface
{
    public function process($message): void
    {
        $data = json_decode($message->body, true);

        // regra de negócio — o consumer decide ack/nack/reject
        $message->ack();
    }
}
```

### 3. Publique

```php
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\QueueProducer;

// Recomendado: a prioridade é inferida de priority.routes.<message_type>.priority
app(QueueProducer::class)->produceRouted('meu_tipo', ['id' => 123]);
app(QueueProducer::class)->produceRoutedBatch('meu_tipo', $payloads);

// Override explícito da prioridade (decidida em tempo de execução)
app(QueueProducer::class)->producePriority('low', 'meu_tipo', ['id' => 123]);
app(QueueProducer::class)->producePriorityBatch('low', 'meu_tipo', $payloads);
```

`produceRouted*` lançam `InvalidArgumentException` se o `message_type` não estiver em `priority.routes` (ou a rota não tiver `priority`): é melhor falhar rápido do que publicar em `default` sem querer. `producePriority(null, …)` cai em `default`.

Os argumentos da fila (DLQ, delivery limit) são aplicados na publicação pela mesma `PriorityQueueTopology` que o consumer usa, evitando `PRECONDITION_FAILED`.

### 4. Rode os workers

A lib registra **três commands** de consumo, nomeados com o `command_prefix`:

```bash
php artisan meuapp_priority_high
php artisan meuapp_priority_default
php artisan meuapp_priority_low
```

Cada um declara a fila principal com os argumentos de DLQ, garante que a `.dlq` exista e consome via `PriorityMessageRouter`. Não precisa criar nenhuma subclasse. Se quiser um nome fora do padrão:

```php
use Edipoelwes\LaravelRabbitmqWorker\Infrastructure\Queue\Rabbitmq\PriorityQueueConsumerAbstract;

class PriorityDefaultCommand extends PriorityQueueConsumerAbstract
{
    protected $signature = 'nome-fora-do-padrao';
    protected string $priority = 'default';
}
```

Mensagens sem o header `message_type`, com tipo não mapeado, ou cujo consumer não tem `process()` são rejeitadas com `reject(false)` e logadas — a fila nunca trava. Exceções lançadas pelo roteamento também viram `reject(false)`.

> Workers são processos de longa duração: **reinicie-os** depois de alterar `priority.routes` ou o config.

### 5. DLQ por fila de prioridade

Com `dead_letter.enabled = true`, a fila principal é declarada com:

```
x-dead-letter-exchange     = ''
x-dead-letter-routing-key  = '<fila>.dlq'
x-delivery-limit           = dead_letter.delivery_limit   (padrão 3)
```

No `process()`:

- `ack()` — concluída.
- `reject(false)` — vai direto para a `.dlq` (erro irrecuperável: payload inválido etc.).
- `nack(true)` — reentrega na mesma fila (falha transitória). Ao passar de `x-delivery-limit`, **o próprio RabbitMQ** manda para a `.dlq` — não é preciso contar tentativas no código. Isso evita o loop infinito de uma mensagem "envenenada" travando a fila.

Personalização por prioridade (chaves ausentes caem para o valor global):

```php
'dead_letter' => [
    'enabled' => true,
    'suffix' => '.dlq',
    'delivery_limit' => 3,
    'queue_type' => 'quorum',          // tipo da fila .dlq
    'priorities' => [
        'high'    => [],
        'default' => ['delivery_limit' => 5],
        'low'     => ['enabled' => false],   // sem DLQ só para low
    ],
],
```

> Retry com atraso (fila `.retry` + `x-message-ttl`) é outro mecanismo e **não** faz parte da lib. A DLQ aqui só impede que mensagens esgotadas ou irrecuperáveis travem a fila principal.

### 6. Publicando no namespace de outro sistema (`remotes`)

Quando dois sistemas compartilham o broker e cada um é dono das suas filas de prioridade (ex.: `dasa_priority_*` consumidas pelo DASA), o produtor publica nas filas do **outro** sistema declarando a topologia dele em `priority.remotes`:

```php
'priority' => [
    // LOCAL: filas que ESTE app consome
    'queues' => [
        'high' => 'eco-utm_priority_high',
        'default' => 'eco-utm_priority_default',
        'low' => 'eco-utm_priority_low',
    ],

    // REMOTAS: só publicação. `queues` e `dead_letter` DEVEM espelhar a config
    // do sistema dono, senão o queue_declare gera PRECONDITION_FAILED.
    'remotes' => [
        'dasa' => [
            'queues' => [
                'high' => 'dasa_priority_high',
                'default' => 'dasa_priority_default',
                'low' => 'dasa_priority_low',
            ],
            'dead_letter' => [
                'enabled' => true,
                'suffix' => '.dlq',
                'delivery_limit' => 3,
                'queue_type' => 'quorum',
            ],
        ],
    ],

    'routes' => [
        // outbound: publica na fila do DASA; sem 'consumer' (quem processa é o DASA)
        'eco-utm_flight-requests' => ['priority' => 'high', 'remote' => 'dasa'],

        // interna: fila local, com consumer deste app
        'minha_rotina_interna' => ['priority' => 'low', 'consumer' => MinhaRotina::class],
    ],
],
```

```php
// O remote é inferido da rota — vai para dasa_priority_high
app(QueueProducer::class)->produceRouted('eco-utm_flight-requests', ['id' => 123]);

// Override explícito: o namespace é o 5º parâmetro
app(QueueProducer::class)->producePriority('high', 'meu_tipo', $payload, [], 'dasa');
```

O **consumo é sempre local**: os commands `<prefix>_priority_*` só consomem `priority.queues`, e a criação das DLQs do namespace remoto é responsabilidade do sistema dono. Uma rota com `remote` inexistente em `priority.remotes` lança `InvalidArgumentException`.

### 7. Teste manual

```bash
# prioridade e remote inferidos de priority.routes
php artisan rabbitmq:priority-publish meu_tipo --payload='{"id":123}'

# override explícito + lote de 5 mensagens
php artisan rabbitmq:priority-publish meu_tipo --priority=low --count=5

# override do namespace remoto
php artisan rabbitmq:priority-publish meu_tipo --priority=high --remote=dasa
```

| Opção | Descrição |
|---|---|
| `message_type` | Header `message_type` (argumento obrigatório) |
| `--payload=` | Corpo JSON (objeto). Padrão `{"ping_id":1}` |
| `--count=` | Quantidade; `> 1` usa publicação em lote |
| `--priority=` | `high`/`default`/`low`; sem ela é inferida da rota |
| `--remote=` | Namespace de `priority.remotes`; sem ele é inferido da rota |

Se o `message_type` não estiver mapeado, o command exige `--priority` e pede confirmação.

## Rodando os workers

`rabbitmq:run` inicia vários workers (cada um um `php artisan <worker>` em subprocesso), repassa a saída deles com o prefixo `[worker]` e avisa quando algum para:

```bash
php artisan rabbitmq:run meuapp_priority_high,meuapp_priority_default,meuapp_priority_low,hello-command
```

Ele **não reinicia** workers que caem — em produção rode sob um supervisor (Supervisor, systemd, Kubernetes) que reinicie o `rabbitmq:run` (ou cada worker individualmente):

```ini
[program:rabbitmq-workers]
command=php /var/www/artisan rabbitmq:run meuapp_priority_high,meuapp_priority_default,meuapp_priority_low
autostart=true
autorestart=true
stopwaitsecs=30
```

## Testes

A suíte usa [Orchestra Testbench](https://packages.tools/testbench) e **não precisa de um broker RabbitMQ** (os pontos que abririam conexão são mockados).

```bash
composer install
composer test        # ou vendor/bin/phpunit
```

Cobre: topologia de prioridade/DLQ/remotes, roteamento de mensagens, `QueueProducer`, argumentos quorum, `QueueBuilder`, registro dos commands pelo provider e o `rabbitmq:priority-publish`.

## Licença

MIT. Veja [LICENSE.md](LICENSE.md).
