<?php

namespace App\Modules\Core\Events;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Events for other services. Each is written in the same transaction as the change it tells about, so neither is kept
 * without the other; `events:relay` sends them on. Their contracts are in coderstuff-docs, `events/`.
 */
final class Outbox
{
    /** @param  array<string, mixed>  $data  IDs and states only: no names or other personal data */
    public static function record(string $type, int $version, array $data): void
    {
        if (DB::connection('tenant')->transactionLevel() === 0) {
            throw new LogicException("Record {$type} inside the transaction that makes the change.");
        }

        DB::connection('tenant')->table('core.outbox')->insert([
            'type' => $type, 'version' => $version, 'data' => json_encode((object) $data, JSON_THROW_ON_ERROR),
        ]);
    }
}
