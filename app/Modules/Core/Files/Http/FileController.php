<?php

namespace App\Modules\Core\Files\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Billing\Entitlements;
use App\Modules\Core\Billing\LimitReached;
use App\Modules\Core\Files\FileType;
use App\Modules\Core\Files\Scanner;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use App\Modules\Core\Tenancy\Tenancy;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Upload, link, remove. Only the one who uploaded a file reaches it here: a module that attaches one to a record
 * decides who else may see it, and gives its own link.
 */
class FileController
{
    use ChangesAccess;

    public function __construct(private readonly Scanner $scanner, private readonly Tenancy $tenancy, private readonly Entitlements $entitlements) {}

    public function store(Request $request): JsonResponse
    {
        $types = implode(',', config('files.types'));
        // Both the name and what is inside must be of an accepted type.
        $request->validate(['file' => ['bail', 'required', 'file', "extensions:{$types}", 'max:'.config('files.max_kb'),
            function (string $attribute, UploadedFile $file, Closure $fail) use ($types): void {
                if (FileType::of($file) === null) {
                    $fail('validation.mimes')->translate(['values' => $types]);
                }
            },
        ]]);
        /** @var UploadedFile $upload */
        $upload = $request->file('file');
        $user = DB::table('core.users')->where('account_id', SignedIn::current()->accountId)->value('id');
        abort_if($user === null, Problem::response(403, 'forbidden', 'forbidden'));

        try {
            $clean = $this->scanner->isClean($upload->getRealPath());
        } catch (RuntimeException $failed) {
            report($failed);

            return Problem::response(503, 'scan_unavailable', 'scan_unavailable');
        }

        if (! $clean) {
            $this->audit('file.refused', (string) $user, after: ['name' => $upload->getClientOriginalName()]);

            return Problem::response(422, 'infected', 'infected', 'file');
        }

        $data = [
            'id' => (string) Str::uuid7(),
            'name' => Str::limit($upload->getClientOriginalName(), 250, ''),
            'mime' => (string) FileType::of($upload),
            'size' => $upload->getSize(),
            'sha256' => (string) hash_file('sha256', $upload->getRealPath()),
            'uploaded_by' => $user,
        ];

        if (Storage::disk('files')->putFileAs('files', $upload, $data['id']) === false) {
            throw new RuntimeException('The file could not be stored.');
        }

        try {
            DB::transaction(function () use ($data): void {
                // One at a time, so two uploads cannot both take the last of the space.
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['files.storage']);
                $used = (int) DB::table('core.files')->sum('size');

                if (! $this->entitlements->fits('storage_mb', (int) ceil(($used + $data['size']) / 1_048_576))) {
                    throw new LimitReached('storage_mb');
                }

                DB::table('core.files')->insert($data);
                $this->audit('file.created', $data['id'], after: ['name' => $data['name'], 'size' => $data['size']]);
            });
        } catch (LimitReached) {
            Storage::disk('files')->delete("files/{$data['id']}");
            $this->audit('file.refused', (string) $user, after: ['name' => $data['name'], 'reason' => 'storage_limit']);

            return Problem::response(403, 'limit_reached', 'limit_reached');
        }

        return new JsonResponse(array_intersect_key($data, array_flip(['id', 'name', 'mime', 'size'])), 201);
    }

    public function link(string $file): JsonResponse
    {
        $this->own($file);

        return $this->linkTo($file);
    }

    /** For a module that has decided this person may have the file. */
    public function linkTo(string $file): JsonResponse
    {
        $until = now()->addMinutes(config('files.link_minutes'));

        return new JsonResponse([
            // Relative, so it works on whatever address the company is reached by; it names the company it is for.
            'url' => URL::temporarySignedRoute('files.download', $until, ['file' => $file, 'company' => $this->tenancy->id()], absolute: false),
            'expires_at' => $until->toIso8601ZuluString(),
        ]);
    }

    /** No sign-in: the signature is the permission, for a few minutes. */
    public function download(Request $request, string $file): StreamedResponse
    {
        abort_unless($request->query('company') === $this->tenancy->id(), 404);
        $found = $this->find('core.files', $file);
        /** @var object{name: string, mime: string} $found */
        $disk = Storage::disk('files');
        abort_unless($disk->exists("files/{$file}"), 404);

        // Always saved, never shown in the page: an uploaded file is not part of the application.
        return $disk->download("files/{$file}", $found->name, [
            'Content-Type' => $found->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(string $file): Response
    {
        try {
            DB::transaction(function () use ($file): void {
                $found = $this->own($file);
                DB::table('core.files')->where('id', $file)->delete();
                $this->audit('file.deleted', $file, ['name' => $found->name]);
            });
        } catch (QueryException $refused) {
            // A record still points at it.
            abort_if($refused->getCode() === '23503', Problem::response(409, 'in_use', 'in_use'));

            throw $refused;
        }
        // After the row: a left-over object costs space, a row without one breaks a page.
        Storage::disk('files')->delete("files/{$file}");

        return response()->noContent();
    }

    /** @return object{name: string} someone else's file is as good as missing */
    private function own(string $file): object
    {
        /** @var object{name: string, uploaded_by: string} $found */
        $found = $this->find('core.files', $file);
        $mine = DB::table('core.users')->where('id', $found->uploaded_by)->where('account_id', SignedIn::current()->accountId)->exists();
        abort_unless($mine, 404);

        return $found;
    }
}
