<?php

namespace App\Modules\Core\Approvals\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Approvals\Approvals;
use App\Modules\Core\Approvals\Conditions;
use App\Modules\Core\Http\Like;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The pipelines a company sets up. A change makes a new version; requests already running keep theirs. */
class PipelineController
{
    use ChangesAccess;

    private const TYPE = 'regex:/^[a-z][a-z0-9_.]{0,59}$/';

    public function __construct(private readonly Approvals $approvals) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'request_type' => ['nullable', 'string', 'max:60'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['name', '-name'])],
        ]);
        $sort = $input['sort'] ?? null;
        $page = DB::table('core.approval_pipelines')
            ->when($input['request_type'] ?? null, fn ($query, string $type) => $query->where('request_type', $type))
            ->when($input['search'] ?? null, fn ($query, string $text) => $query->where('name', 'ilike', Like::anywhere($text)))
            // Unasked, in the order they are tried.
            ->when($sort, fn ($query) => $query->orderBy('name', $sort === '-name' ? 'desc' : 'asc'),
                fn ($query) => $query->orderBy('request_type')->orderBy('priority')->orderBy('name'))
            ->orderBy('id')->paginate(50);
        $page->through(fn (object $pipeline) => $this->read($pipeline));

        return new JsonResponse([...$page->toArray(), 'names' => (object) $this->names(array_merge([], ...array_column($page->items(), 'steps')))]);
    }

    public function show(string $pipeline): JsonResponse
    {
        $found = $this->read($this->find('core.approval_pipelines', $pipeline));

        return new JsonResponse([...$found, 'names' => (object) $this->names($found['steps'])]);
    }

    /** "Test a request": which pipeline would take it, and who would be asked if the caller sent it. */
    public function test(Request $request): JsonResponse
    {
        $input = $request->validate([
            'request_type' => ['required', 'string', self::TYPE],
            'facts' => ['array'],
            'requested_by' => ['required', 'uuid'],
        ]);

        return new JsonResponse(['route' => $this->approvals->preview($input['request_type'], $input['facts'] ?? [], $input['requested_by'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->input($request);

        return $this->change(function () use ($data): JsonResponse {
            $id = (string) DB::table('core.approval_pipelines')->insertGetId($this->row($data));
            $this->audit('pipeline.created', $id, after: $data);

            return new JsonResponse(['id' => $id], 201);
        });
    }

    public function update(Request $request, string $pipeline): Response
    {
        $data = $this->input($request);

        return $this->change(function () use ($pipeline, $data): Response {
            $before = $this->read($this->find('core.approval_pipelines', $pipeline));
            DB::table('core.approval_pipelines')->where('id', $pipeline)->update([
                ...$this->row($data), 'version' => $before['version'] + 1, 'updated_at' => now(),
            ]);
            // The log keeps what each earlier version said.
            $this->audit('pipeline.updated', $pipeline, array_intersect_key($before, $data + ['version' => 0]), $data);

            return response()->noContent();
        });
    }

    public function destroy(string $pipeline): Response
    {
        return $this->change(function () use ($pipeline): Response {
            $found = $this->read($this->find('core.approval_pipelines', $pipeline));
            DB::table('core.approval_pipelines')->where('id', $pipeline)->delete();
            $this->audit('pipeline.deleted', $pipeline, $found);

            return response()->noContent();
        });
    }

    /**
     * What the approvers in these steps are called, for someone who may not list people or roles.
     *
     * @param  array<mixed>  $steps
     * @return array<string, string>
     */
    private function names(array $steps): array
    {
        $ids = [];

        foreach ($steps as $step) {
            /** @var array{approvers: list<array{id: string}>, escalate_to?: list<array{id: string}>} $step */
            array_push($ids, ...array_column([...$step['approvers'], ...$step['escalate_to'] ?? []], 'id'));
        }

        return $this->approvals->names($ids);
    }

    /** @return array<string, mixed> */
    private function read(object $pipeline): array
    {
        $row = (array) $pipeline;

        return [...$row, 'conditions' => json_decode((string) $row['conditions'], true), 'steps' => json_decode((string) $row['steps'], true)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function row(array $data): array
    {
        return [...$data, 'conditions' => json_encode($data['conditions']), 'steps' => json_encode($data['steps'])];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function change(callable $work): mixed
    {
        try {
            return DB::transaction(fn () => $work());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('identity.name_taken')]);
        }
    }

    /** @return array<string, mixed> the whole record: what is left out takes its default */
    private function input(Request $request): array
    {
        $who = fn (string $at): array => [
            "{$at}.*.type" => ['required', Rule::in(['user', 'role'])],
            "{$at}.*.id" => ['required', 'uuid'],
        ];
        $value = function (string $attribute, mixed $value, Closure $fail) use ($request): void {
            $op = $request->input(str_replace('.value', '.op', $attribute));
            $fits = $op === 'in'
                ? is_array($value) && $value !== [] && array_all($value, fn (mixed $one): bool => is_scalar($one))
                : is_scalar($value) && (! in_array($op, ['gt', 'gte', 'lt', 'lte'], true) || Conditions::isNumber($value));

            if (! $fits) {
                $fail('validation.in')->translate();
            }
        };

        $data = $request->validate([
            'request_type' => ['required', 'string', self::TYPE],
            'name' => ['required', 'string', 'max:200'],
            'priority' => ['integer', 'between:0,1000'],
            'is_active' => ['boolean'],
            'conditions' => ['array', 'list', 'max:20'],
            'conditions.*.field' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,49}$/'],
            'conditions.*.op' => ['required', Rule::in(Conditions::OPERATORS)],
            'conditions.*.value' => ['present', $value],
            'steps' => ['required', 'array', 'list', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:100'],
            'steps.*.mode' => ['required', Rule::in(['any', 'all'])],
            'steps.*.approvers' => ['required', 'array', 'list', 'max:20'],
            ...$who('steps.*.approvers'),
            'steps.*.escalate_after_hours' => ['required_with:steps.*.escalate_to', 'integer', 'between:1,720'],
            'steps.*.escalate_to' => ['required_with:steps.*.escalate_after_hours', 'array', 'list', 'max:20'],
            ...$who('steps.*.escalate_to'),
        ]);

        $this->requireKnown($data['steps']);

        return [
            'request_type' => $data['request_type'], 'name' => $data['name'], 'priority' => (int) ($data['priority'] ?? 100),
            'is_active' => (bool) ($data['is_active'] ?? true), 'conditions' => $data['conditions'] ?? [],
            'steps' => array_map(function (array $step): array {
                if (isset($step['escalate_after_hours'])) {
                    $step['escalate_after_hours'] = (int) $step['escalate_after_hours'];
                }

                return $step;
            }, $data['steps']),
        ];
    }

    /** @param  list<array{approvers: list<array{type: string, id: string}>, escalate_to?: list<array{type: string, id: string}>}>  $steps */
    private function requireKnown(array $steps): void
    {
        $known = [];

        foreach ($steps as $index => $step) {
            foreach (['approvers', 'escalate_to'] as $list) {
                foreach ($step[$list] ?? [] as $at => $who) {
                    $table = $who['type'] === 'user' ? 'core.users' : 'core.roles';
                    $known["{$table}.{$who['id']}"] ??= DB::table($table)->where('id', $who['id'])
                        ->when($table === 'core.users', fn ($query) => $query->where('status', 'active'))->exists();

                    if (! $known["{$table}.{$who['id']}"]) {
                        $name = "steps.{$index}.{$list}.{$at}.id";

                        throw ValidationException::withMessages([$name => __('validation.exists', ['attribute' => $name])]);
                    }
                }
            }
        }
    }
}
