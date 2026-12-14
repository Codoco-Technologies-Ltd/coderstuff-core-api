<?php

namespace Tests\Feature\Events;

use App\Modules\Core\Approvals\Approvals;
use App\Modules\Core\Events\Broker;
use App\Modules\Core\Events\Outbox;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use RuntimeException;
use Tests\Feature\CompanyTestCase;

class OutboxTest extends CompanyTestCase
{
    public function test_an_event_is_kept_only_together_with_its_change(): void
    {
        $this->in(function (): void {
            try {
                DB::transaction(function (): void {
                    Outbox::record('thing.done', 1, []);

                    throw new RuntimeException('The change failed.');
                });
            } catch (RuntimeException) {
            }

            $this->assertSame(0, DB::table('core.outbox')->count());
            $this->expectException(LogicException::class);
            Outbox::record('thing.done', 1, []);
        });
    }

    public function test_no_event_is_lost_while_the_broker_is_down(): void
    {
        $this->broker(fn (AMQPChannel $channel) => $channel->queue_purge(Broker::UNROUTED));
        $port = config('services.rabbitmq.port');
        config(['services.rabbitmq.port' => 1]); // nothing listens here

        $asker = $this->member('employee')['user'];
        $approver = $this->member()['user'];
        $request = $this->decide($asker, $approver);

        $this->assertSame(1, Artisan::call('events:relay'));
        $this->assertSame(2, $this->in(fn () => DB::table('core.outbox')->whereNull('sent_at')->count()));

        config(['services.rabbitmq.port' => $port]);
        $this->assertSame(0, Artisan::call('events:relay'));

        $this->assertSame(0, $this->in(fn () => DB::table('core.outbox')->whereNull('sent_at')->count()));
        $id = $this->in(fn () => DB::table('core.outbox')->where('type', 'approval.decided')->sole()->id);
        $this->broker(function (AMQPChannel $channel) use ($id, $request, $asker, $approver): void {
            $assigned = json_decode((string) $channel->basic_get(Broker::UNROUTED, true)?->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('approval.assigned', $assigned['type']);
            $this->assertEquals([
                'request_id' => $request, 'request_type' => 'leave', 'step' => 0, 'user_ids' => [$approver],
                'requested_by' => $asker, 'escalated' => false,
            ], $assigned['data']);

            $message = $channel->basic_get(Broker::UNROUTED, true);
            $this->assertNotNull($message);
            $this->assertSame($id, $message->get('message_id'));

            // The contract: coderstuff-docs, events/approval.decided.v1.schema.json.
            $event = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['event_id', 'type', 'version', 'tenant_id', 'occurred_at', 'data'], array_keys($event));
            $this->assertSame([$id, 'approval.decided', 1, $this->acme], [$event['event_id'], $event['type'], $event['version'], $event['tenant_id']]);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', $event['occurred_at']);
            $data = $event['data'];
            ksort($data);
            $this->assertSame([
                'request_id' => $request, 'request_type' => 'leave', 'requested_by' => $asker, 'status' => 'cancelled',
                'subject_id' => null, 'subject_type' => null,
            ], $data);
        });

        // Sent once: a later run has nothing to do.
        $this->assertSame(0, Artisan::call('events:relay'));
        $this->broker(fn (AMQPChannel $channel) => $this->assertNull($channel->basic_get(Broker::UNROUTED, true)));
    }

    /** A leave request, cancelled by the person who asked. */
    private function decide(string $asker, string $approver): string
    {
        return (string) $this->in(function () use ($asker, $approver): string {
            DB::table('core.approval_pipelines')->insert([
                'request_type' => 'leave', 'name' => 'Leave',
                'steps' => json_encode([['name' => 'Check', 'mode' => 'any', 'approvers' => [['type' => 'user', 'id' => $approver]]]]),
            ]);
            $approvals = app(Approvals::class);
            $id = $approvals->submit('leave', 'Two days', $asker);
            $approvals->cancel($id, $asker);

            return $id;
        });
    }

    /** @param  Closure(AMQPChannel): mixed  $work */
    private function broker(Closure $work): void
    {
        $config = config('services.rabbitmq');
        $connection = new AMQPStreamConnection($config['host'], (int) $config['port'], $config['user'], $config['password']);
        $channel = $connection->channel();
        // As the relay declares it, so that either may come first.
        $channel->queue_declare(Broker::UNROUTED, durable: true, auto_delete: false);

        try {
            $work($channel);
        } finally {
            $connection->close();
        }
    }
}
