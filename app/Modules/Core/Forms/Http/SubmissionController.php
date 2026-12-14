<?php

namespace App\Modules\Core\Forms\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Files\Http\FileController;
use App\Modules\Core\Forms\FieldSet;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Filled-in forms. Any member sends one; reading them takes a permission. */
class SubmissionController
{
    use ChangesAccess;

    public function index(string $form): JsonResponse
    {
        $this->find('core.forms', $form);
        $page = DB::table('core.form_submissions as s')->join('core.users as u', 'u.id', '=', 's.submitted_by')
            ->where('s.form_id', $form)->orderByDesc('s.id')
            ->select('s.id', 's.answers', 's.submitted_by', 'u.name as submitted_by_name', 's.created_at')->paginate(50);

        return new JsonResponse($page->through(function (object $row): array {
            $row = (array) $row;

            return [...$row, 'answers' => json_decode((string) $row['answers'], false)];
        }));
    }

    public function store(Request $request, string $form): JsonResponse
    {
        $input = $request->validate(['answers' => ['present', 'array']])['answers'];

        return DB::transaction(function () use ($form, $input): JsonResponse {
            // Shared, so many can send at once while the definition cannot change under them.
            $found = Str::isUuid($form)
                ? DB::table('core.forms')->where('id', $form)->whereNull('entity')->where('is_active', true)->sharedLock()->first()
                : null;
            abort_if($found === null, 404);
            $user = DB::table('core.users')->where('account_id', SignedIn::current()->accountId)->value('id');
            abort_if($user === null, Problem::response(403, 'forbidden', 'forbidden'));

            /** @var object{fields: string} $found */
            $fields = json_decode($found->fields, true);
            $answers = FieldSet::validate($fields, $input, 'answers');
            $files = $this->attached($fields, $answers, (string) $user);

            $id = (string) DB::table('core.form_submissions')->insertGetId([
                'form_id' => $form, 'answers' => json_encode((object) $answers), 'submitted_by' => $user,
            ]);
            DB::table('core.form_submission_files')->insert(array_map(fn (string $file) => ['submission_id' => $id, 'file_id' => $file], $files));

            return new JsonResponse(['id' => $id], 201);
        });
    }

    /** A link to a file someone else sent with a form, for whoever may read the form's answers. */
    public function file(FileController $files, string $form, string $submission, string $file): JsonResponse
    {
        abort_unless(Str::isUuid($form) && Str::isUuid($submission) && Str::isUuid($file), 404);
        abort_unless(DB::table('core.form_submission_files as f')->join('core.form_submissions as s', 's.id', '=', 'f.submission_id')
            ->where(['s.form_id' => $form, 's.id' => $submission, 'f.file_id' => $file])->exists(), 404);

        return $files->linkTo($file);
    }

    /**
     * Only the sender's own files, or sending a form would hand them someone else's.
     *
     * @param  list<array{key: string, type: string, file_types?: list<string>, max_kb?: int}>  $fields
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function attached(array $fields, array $answers, string $user): array
    {
        $all = [];

        foreach ($fields as $field) {
            if ($field['type'] !== 'file' || ! isset($answers[$field['key']])) {
                continue;
            }

            foreach ($answers[$field['key']] as $id) {
                /** @var object{name: string, size: int}|null $file */
                $file = DB::table('core.files')->where('id', $id)->where('uploaded_by', $user)->sharedLock()->first(['name', 'size']);
                $types = $field['file_types'] ?? [];

                if ($file === null
                    || ($types !== [] && ! in_array(strtolower(pathinfo($file->name, PATHINFO_EXTENSION)), $types, true))
                    || $file->size > ($field['max_kb'] ?? config('files.max_kb')) * 1024) {
                    $at = "answers.{$field['key']}";

                    throw ValidationException::withMessages([$at => __('validation.exists', ['attribute' => $at])]);
                }
                // One file named twice, in either letter case, is one link.
                $all[strtolower($id)] = strtolower($id);
            }
        }

        return array_values($all);
    }
}
