<?php

namespace App\Modules\Core\Events;

use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Run every few seconds by the scheduler. A row is marked sent only after the broker has confirmed it, so an event
 * can arrive twice but is never dropped: consumers ignore an `event_id` they have seen, and do not rely on order.
 */
class RelayEventsCommand extends Command
{
    private const BATCH = 100;

    protected $signature = 'events:relay';

    protected $description = 'Send waiting events to the message broker, for every company';

    public function handle(Tenancy $tenancy, Broker $broker): int
    {
        $failed = 0;

        // shortcut: opens every company each run; keep a central "has events" mark when there are hundreds.
        foreach ($tenancy->provisioned() as $tenant) {
            try {
                $tenancy->run($tenant->id, function () use ($broker, $tenant): void {
                    while ($this->send($broker, $tenant->id) === self::BATCH);
                });
            } catch (BrokerUnavailable $e) {
                // There is one broker, so the other companies would fail the same way.
                report($e);

                return self::FAILURE;
            } catch (Throwable $e) {
                $failed++;
                report($e);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return int how many went */
    private function send(Broker $broker, string $tenantId): int
    {
        return DB::transaction(function () use ($broker, $tenantId): int {
            // Locked, so that a second relay passes over these instead of sending them too.
            $events = DB::table('core.outbox')->whereNull('sent_at')->orderBy('id')->limit(self::BATCH)
                ->lock('for update skip locked')->get(['id', 'type', 'version', 'data', 'occurred_at']);

            if ($events->isEmpty()) {
                return 0;
            }

            $broker->publish(array_values($events->map(fn (object $event): array => [
                'id' => $event->id,
                'type' => $event->type,
                'body' => json_encode([
                    'event_id' => $event->id, 'type' => $event->type, 'version' => $event->version, 'tenant_id' => $tenantId,
                    'occurred_at' => Carbon::parse($event->occurred_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
                    'data' => json_decode($event->data, flags: JSON_THROW_ON_ERROR),
                ], JSON_THROW_ON_ERROR),
            ])->all()));

            DB::table('core.outbox')->whereIn('id', $events->pluck('id'))->update(['sent_at' => now()]);

            return $events->count();
        });
    }
}
