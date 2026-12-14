<?php

namespace App\Modules\Core\Organisation\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Forms\FieldSet;
use App\Modules\Core\Http\Like;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Organisation\IsoCode;
use App\Modules\Core\Organisation\Units;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Companies, branches and departments: the same list, add, change and remove for each. */
class UnitController
{
    use ChangesAccess;

    /** Address => the name of one of them, in the audit log and in role assignments. */
    public const KINDS = ['companies' => 'company', 'branches' => 'branch', 'departments' => 'department'];

    public function index(Request $request, string $kind): JsonResponse
    {
        $input = $request->validate(['company_id' => ['nullable', 'uuid'], 'search' => ['nullable', 'string', 'max:100']]);

        return new JsonResponse(DB::table($this->table($kind))
            ->when($kind !== 'companies' ? $input['company_id'] ?? null : null, fn (Builder $q, string $id) => $q->where('company_id', $id))
            ->when($input['search'] ?? null, fn (Builder $q, string $text) => $q->where('name', 'ilike', Like::anywhere($text)))
            ->orderBy('name')->orderBy('id')->paginate(100)
            ->through(fn (object $row): array => $this->read((array) $row)));
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        $data = $this->input($request, $kind, new: true);

        return $this->change(function () use ($kind, $data): JsonResponse {
            if ($kind !== 'companies') {
                $this->lockCompany($data['company_id']);
            }
            $this->requireParent($data['company_id'] ?? '', $data['parent_id'] ?? null);
            $data['custom_fields'] = $this->customFields($kind, $data['custom_fields'] ?? []);
            $id = (string) DB::table($this->table($kind))->insertGetId($this->row($data));
            $this->audit(self::KINDS[$kind].'.created', $id, after: $data);

            return new JsonResponse(['id' => $id], 201);
        });
    }

    public function update(Request $request, string $kind, string $unit): Response
    {
        $data = $this->input($request, $kind, new: false);

        return $this->change(function () use ($kind, $unit, $data): Response {
            // The company first, then the unit: the same order as adding, so two changes cannot wait on each other.
            $company = $kind === 'departments' ? DB::table($this->table($kind))->where('id', $this->id($unit))->value('company_id') : null;

            if ($company !== null) {
                $this->lockCompany($company);
            }
            $before = $this->read((array) $this->find($this->table($kind), $unit));
            $this->requireParent((string) $company, $data['parent_id'] ?? null, $unit);
            if (isset($data['custom_fields'])) {
                $data['custom_fields'] = $this->customFields($kind, $data['custom_fields'], (array) $before['custom_fields']);
            }
            DB::table($this->table($kind))->where('id', $unit)->update([...$this->row($data), 'updated_at' => now()]);
            $this->audit(self::KINDS[$kind].'.updated', $unit, array_intersect_key($before, $data), $data);

            return response()->noContent();
        });
    }

    public function destroy(string $kind, string $unit): Response
    {
        return $this->change(function () use ($kind, $unit): Response {
            $found = (array) $this->find($this->table($kind), $unit);
            $one = self::KINDS[$kind];
            // Access that names a unit keeps it, except access that has run out.
            $named = DB::table('core.role_assignments')->whereRaw('units @> ?::jsonb', [json_encode(["{$one}:{$unit}"])]);
            (clone $named)->where('expires_at', '<=', now())->delete();
            abort_if($named->exists(), Problem::response(409, 'in_use', 'in_use'));
            DB::table($this->table($kind))->where('id', $unit)->delete();
            $this->audit("{$one}.deleted", $unit, ['name' => $found['name']]);

            return response()->noContent();
        });
    }

    /**
     * One transaction, with what the database refuses said in the caller's words.
     *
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
        } catch (QueryException $refused) {
            // Something still belongs to it.
            abort_if($refused->getCode() === '23503', Problem::response(409, 'in_use', 'in_use'));

            throw $refused;
        }
    }

    /**
     * @param  array<mixed>  $input
     * @param  array<mixed>  $stored
     * @return array<string, mixed>
     */
    private function customFields(string $kind, array $input, array $stored = []): array
    {
        $fields = DB::table('core.forms')->where('entity', self::KINDS[$kind])->value('fields');
        $fields = $fields === null ? [] : json_decode((string) $fields, true);
        // A client sends back what it read: values of fields since removed are dropped, not refused.
        $input = array_diff_key($input, array_diff_key($stored, array_column($fields, null, 'key')));

        return FieldSet::validate($fields, $input, 'custom_fields');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> as the database takes it
     */
    private function row(array $data): array
    {
        return isset($data['custom_fields']) ? [...$data, 'custom_fields' => json_encode((object) $data['custom_fields'])] : $data;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function read(array $row): array
    {
        return [...$row, 'custom_fields' => (object) json_decode((string) $row['custom_fields'], true)];
    }

    private function table(string $kind): string
    {
        return Units::TABLES[self::KINDS[$kind]];
    }

    private function id(string $unit): ?string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $unit) === 1 ? $unit : null;
    }

    /** Changes to one company's units take turns, so two cannot put departments under each other. */
    private function lockCompany(string $id): void
    {
        if (DB::table('core.companies')->where('id', $id)->lockForUpdate()->value('id') === null) {
            throw ValidationException::withMessages(['company_id' => __('validation.exists', ['attribute' => 'company_id'])]);
        }
    }

    private function requireParent(string $company, ?string $parent, ?string $of = null): void
    {
        for ($at = $parent; $at !== null; $at = $row->parent_id) {
            $row = DB::table('core.departments')->where('id', $at)->where('company_id', $company)->first(['parent_id']);

            if ($at === $of || $row === null) {
                throw ValidationException::withMessages(['parent_id' => __('validation.exists', ['attribute' => 'parent_id'])]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function input(Request $request, string $kind, bool $new): array
    {
        // Custom fields stay as they are unless sent; sent, they are the whole set.
        $rules = ['name' => ['required', 'string', 'max:200'], 'is_active' => ['boolean'], 'custom_fields' => ['sometimes', 'array']];
        $rules += match ($kind) {
            'companies' => [
                'legal_name' => ['nullable', 'string', 'max:200'],
                'tax_id' => ['nullable', 'string', 'max:50'],
                'country_code' => ['required', IsoCode::country()],
                'currency_code' => ['required', IsoCode::currency()],
            ],
            'branches' => ['address' => ['nullable', 'string', 'max:500'], 'timezone' => ['required', 'timezone:all']],
            default => ['parent_id' => ['nullable', 'uuid']],
        };
        // What a unit belongs to is settled when it is added.
        if ($new && $kind !== 'companies') {
            $rules['company_id'] = ['required', 'uuid'];
        }
        $data = $request->validate($rules);

        // A change states the whole record: what is left out is cleared. Whether it is active stays unless said.
        foreach (['legal_name', 'tax_id', 'address', 'parent_id'] as $optional) {
            if (isset($rules[$optional])) {
                $data[$optional] ??= null;
            }
        }

        return $data;
    }
}
