<?php

namespace App\Modules\Core\Events;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/** RabbitMQ: a durable topic exchange `events`, routed by event type. Each consumer declares its own queue. */
class Broker
{
    public const EXCHANGE = 'events';

    /** Keeps what no queue asks for, so nothing is lost before a consumer exists. */
    public const UNROUTED = 'events.unrouted';

    private ?AMQPStreamConnection $connection = null;

    private ?AMQPChannel $channel = null;

    private bool $refused = false;

    /**
     * Returns once the broker has confirmed every message, and throws otherwise.
     *
     * @param  list<array{id: string, type: string, body: string}>  $messages
     *
     * @throws BrokerUnavailable
     */
    public function publish(array $messages): void
    {
        try {
            $channel = $this->channel ??= $this->open();
            $this->refused = false;

            foreach ($messages as $message) {
                $channel->basic_publish(new AMQPMessage($message['body'], [
                    'content_type' => 'application/json', 'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id' => $message['id'], 'type' => $message['type'],
                ]), self::EXCHANGE, $message['type']);
            }

            $channel->wait_for_pending_acks(5);
        } catch (Throwable $e) {
            $this->channel = $this->connection = null;

            throw new BrokerUnavailable('The message broker did not take the events.', previous: $e);
        }

        // @phpstan-ignore if.alwaysFalse (the nack handler sets it during the wait)
        if ($this->refused) {
            throw new BrokerUnavailable('The message broker refused an event.');
        }
    }

    private function open(): AMQPChannel
    {
        /** @var array{host: string, port: int|string, user: string, password: string, vhost: string} $config */
        $config = config('services.rabbitmq');

        // Short timeouts: a broker that is down must not hold rows locked or the scheduler waiting.
        $this->connection = new AMQPStreamConnection(
            $config['host'], (int) $config['port'], $config['user'], $config['password'], $config['vhost'],
            connection_timeout: 3.0, read_write_timeout: 10.0, channel_rpc_timeout: 5.0,
        );

        $channel = $this->connection->channel();
        $channel->confirm_select();
        $channel->set_nack_handler(function (): void {
            $this->refused = true;
        });

        $channel->exchange_declare(self::UNROUTED, 'fanout', durable: true, auto_delete: false);
        $channel->queue_declare(self::UNROUTED, durable: true, auto_delete: false);
        $channel->queue_bind(self::UNROUTED, self::UNROUTED);
        $channel->exchange_declare(self::EXCHANGE, 'topic', durable: true, auto_delete: false,
            arguments: new AMQPTable(['alternate-exchange' => self::UNROUTED]));

        return $channel;
    }
}
