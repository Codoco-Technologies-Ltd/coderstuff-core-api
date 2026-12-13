<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Access\Grants;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the role and assignment endpoints share. */
trait ChangesAccess
{
    /** @param  iterable<object{permission: string, scope: string}>  $wanted  refused unless the caller holds all of it
     * @param  list<string>  $units */
    private function requireHeld(iterable $wanted, array $units = [], ?Carbon $until = null): void
    {
        $grants = app(Grants::class);
        $held = $grants->of(SignedIn::current());

        foreach ($wanted as $item) {
            abort_unless(
                $grants->covers($held[$item->permission] ?? [], $item->scope, $units, $until),
                Problem::response(403, 'cannot_grant', 'cannot_grant'),
            );
        }
    }

    /** The row, or 404: ids of another company are in another database and are simply not here. */
    private function find(string $table, string $id): object
    {
        $row = Str::isUuid($id) ? DB::table($table)->where('id', $id)->lockForUpdate()->first() : null;
        abort_if($row === null, 404);

        return $row;
    }

    /**
     * @param  array<mixed>|null  $before
     * @param  array<mixed>|null  $after
     */
    private function audit(string $action, string $target, ?array $before = null, ?array $after = null): void
    {
        DB::table('core.audit_log')->insert([
            'actor_type' => 'account', 'actor_id' => SignedIn::current()->accountId, 'action' => $action, 'target' => $target,
            'before' => $before === null ? null : json_encode($before), 'after' => $after === null ? null : json_encode($after),
            'ip' => request()->ip(),
        ]);
    }
}
