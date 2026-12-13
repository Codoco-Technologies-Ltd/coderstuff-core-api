<?php

namespace App\Modules\Core\Audit\Http;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Organisation\Units;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the audit logs; nothing writes to them from here. `changes` is what happened inside the company, `sign_ins` is
 * what happened to its members' accounts at this company's address.
 *
 * `before` and `after` are shown as written, so a module must not put a sensitive value in them.
 */
class AuditController
{
    public function __construct(private readonly Identity $identity) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'log' => ['nullable', 'in:changes,sign_ins'],
            'actor' => ['nullable', 'uuid'],
            // "role" is every role action, "role.created" that one.
            'action' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_.]+$/'],
            'target' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
        ]);

        $query = ($input['log'] ?? 'changes') === 'sign_ins' ? $this->identity->auditTrail() : DB::table('core.audit_log');

        if (isset($input['action'])) {
            $action = (string) $input['action'];
            $query->where(fn ($either) => $either->where('action', $action)->orWhere('action', 'like', str_replace('_', '\_', $action).'.%'));
        }

        $time = fn (string $value): string => Carbon::parse($value)->utc()->toIso8601String();
        $page = $query
            ->when($input['actor'] ?? null, fn ($q, $actor) => $q->where('actor_id', $actor))
            ->when($input['target'] ?? null, fn ($q, $target) => $q->where('target', $target))
            ->when($input['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', $time($from)))
            ->when($input['until'] ?? null, fn ($q, $until) => $q->where('created_at', '<', $time($until)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50, ['id', 'created_at', 'actor_type', 'actor_id', 'on_behalf_of', 'action', 'target', 'before', 'after', 'ip']);

        // The accounts live in another database, so names come from the company's own list of users.
        $names = DB::table('core.users')->whereIn('account_id', $page->getCollection()->pluck('actor_id')->filter()->unique()->values())->pluck('name', 'account_id');

        return new JsonResponse(['names' => (object) $this->names($page->getCollection())] + $page->through(function (object $row) use ($names): array {
            /** @var object{id: int, created_at: string, actor_type: string, actor_id: ?string, on_behalf_of: ?string, action: string, target: ?string, before: ?string, after: ?string, ip: ?string} $row */
            return [
                'id' => $row->id,
                'at' => Carbon::parse($row->created_at)->toIso8601ZuluString(),
                'actor' => ['type' => $row->actor_type, 'id' => $row->actor_id, 'name' => $row->actor_id === null ? null : $names->get($row->actor_id)],
                'on_behalf_of' => $row->on_behalf_of,
                'action' => $row->action,
                'target' => $row->target,
                'before' => $row->before === null ? null : json_decode($row->before, true),
                'after' => $row->after === null ? null : json_decode($row->after, true),
                'ip' => $row->ip,
            ];
        })->toArray());
    }

    /**
     * Names for the ids an entry points at, so that a reader sees people and roles rather than numbers.
     *
     * @param  Collection<int, mixed>  $entries
     * @return array<string, string>
     */
    private function names(Collection $entries): array
    {
        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', (string) json_encode($entries), $found);
        $ids = array_values(array_unique($found[0]));

        $names = [];

        foreach (['core.users', 'core.roles', ...array_values(Units::TABLES)] as $table) {
            $names += DB::table($table)->whereIn('id', $ids)->pluck('name', 'id')->all();
        }

        return $names;
    }
}
