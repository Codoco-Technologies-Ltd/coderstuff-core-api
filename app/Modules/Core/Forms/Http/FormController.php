<?php

namespace App\Modules\Core\Forms\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Forms\FieldSet;
use App\Modules\Core\Http\Like;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Organisation\Units;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The form builder. Every member reads the definitions, to draw them; changing them takes a permission. */
class FormController
{
    use ChangesAccess;

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'entity' => ['nullable', Rule::in(array_keys(Units::TABLES))],
            // Forms people can fill in now, custom field sets, or those switched off.
            'kind' => ['nullable', Rule::in(['open', 'fields', 'off'])],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['title', '-title'])],
        ]);
        $page = DB::table('core.forms')
            ->when($input['entity'] ?? null, fn ($q, string $entity) => $q->where('entity', $entity))
            ->when($input['kind'] ?? null, fn ($q, string $kind) => match ($kind) {
                'open' => $q->whereNull('entity')->where('is_active', true),
                'fields' => $q->whereNotNull('entity'),
                default => $q->where('is_active', false),
            })
            ->when($input['search'] ?? null, fn ($q, string $text) => $q->where('title', 'ilike', Like::anywhere($text)))
            ->orderBy('title', ($input['sort'] ?? '') === '-title' ? 'desc' : 'asc')->orderBy('id')->paginate(50);

        return new JsonResponse($page->through(fn (object $form) => self::read($form)));
    }

    public function show(string $form): JsonResponse
    {
        return new JsonResponse(self::read($this->find('core.forms', $form)));
    }

    public function store(Request $request): JsonResponse
    {
        $entity = $request->validate(['entity' => ['nullable', Rule::in(array_keys(Units::TABLES))]])['entity'] ?? null;
        $data = $this->input($request, $entity);

        return $this->change(function () use ($entity, $data): JsonResponse {
            $id = (string) DB::table('core.forms')->insertGetId([...$data, 'entity' => $entity, 'fields' => json_encode($data['fields'])]);
            $this->audit('form.created', $id, after: [...$data, 'entity' => $entity]);

            return new JsonResponse(['id' => $id], 201);
        });
    }

    public function update(Request $request, string $form): Response
    {
        return $this->change(function () use ($request, $form): Response {
            // What a form is bound to is settled when it is added.
            $before = self::read($this->find('core.forms', $form));
            $data = $this->input($request, $before['entity']);
            DB::table('core.forms')->where('id', $form)->update([...$data, 'fields' => json_encode($data['fields']), 'updated_at' => now()]);
            $this->audit('form.updated', $form, array_intersect_key($before, $data), $data);

            return response()->noContent();
        });
    }

    public function destroy(string $form): Response
    {
        return $this->change(function () use ($form): Response {
            $found = self::read($this->find('core.forms', $form));
            DB::table('core.forms')->where('id', $form)->delete();
            $this->audit('form.deleted', $form, ['title' => $found['title'], 'fields' => $found['fields']]);

            return response()->noContent();
        });
    }

    /** @return array<string, mixed> */
    private static function read(object $form): array
    {
        $form = (array) $form;

        return [...$form, 'fields' => json_decode((string) $form['fields'], true)];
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
        } catch (UniqueConstraintViolationException $taken) {
            $at = str_contains($taken->getMessage(), 'forms_entity') ? 'entity' : 'title';

            throw ValidationException::withMessages([$at => __('identity.name_taken')]);
        } catch (QueryException $refused) {
            // It has been filled in: deactivate it instead.
            abort_if($refused->getCode() === '23503', Problem::response(409, 'in_use', 'in_use'));

            throw $refused;
        }
    }

    /** @return array{title: string, fields: list<array<string, mixed>>, is_active?: bool} */
    private function input(Request $request, ?string $entity): array
    {
        $choices = 'fields.*.type,select,multi_select';
        // A record holds its values itself, with nowhere to keep hold of a file.
        $types = $entity === null ? FieldSet::TYPES : array_diff(FieldSet::TYPES, ['file']);

        /** @var array{title: string, fields: list<array<string, mixed>>, is_active?: bool} $data */
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            // Custom fields are removed by deleting them, not switched off.
            'is_active' => ['sometimes', 'boolean', ...($entity === null ? [] : ['accepted'])],
            'fields' => ['required', 'array', 'list', 'max:100'],
            'fields.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,49}$/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:200'],
            'fields.*.type' => ['required', Rule::in($types)],
            'fields.*.required' => ['boolean'],
            'fields.*.options' => ["required_if:{$choices}", "prohibited_unless:{$choices}", 'array', 'list', 'max:200',
                function (string $attribute, mixed $options, Closure $fail): void {
                    if (is_array($options) && $options === array_filter($options, 'is_string') && $options !== array_unique($options, SORT_STRING)) {
                        $fail('validation.distinct')->translate();
                    }
                },
            ],
            'fields.*.options.*' => ['required', 'string', 'max:100'],
            'fields.*.file_types' => ['prohibited_unless:fields.*.type,file', 'array', 'list'],
            'fields.*.file_types.*' => [Rule::in(config('files.types'))],
            'fields.*.max_files' => ['prohibited_unless:fields.*.type,file', 'integer', 'between:1,10'],
            'fields.*.max_kb' => ['prohibited_unless:fields.*.type,file', 'integer', 'between:1,'.config('files.max_kb')],
        ]);

        return $data;
    }
}
