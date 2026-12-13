<?php

namespace App\Modules\Core\Organisation\Http;

use App\Modules\Core\Access\Http\ChangesAccess;
use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Organisation\IsoCode;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** How this workspace reads dates, money and words. Kept with the tenant centrally, where sign-in already reads it. */
class SettingsController
{
    use ChangesAccess;

    private const FIELDS = ['locale', 'timezone', 'currency_code', 'week_start', 'fiscal_year_start_month'];

    public function __construct(private readonly Identity $identity) {}

    public function show(): JsonResponse
    {
        return new JsonResponse($this->tenant()->first(self::FIELDS));
    }

    public function update(Request $request): Response
    {
        $data = $request->validate([
            'locale' => ['required', Rule::in(config('app.locales'))],
            'timezone' => ['required', 'timezone:all'],
            'currency_code' => ['required', IsoCode::currency()],
            'week_start' => ['required', 'integer', 'between:1,7'],
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
        ]);

        return DB::transaction(function () use ($data): Response {
            $before = (array) $this->tenant()->first(self::FIELDS);
            // Recorded first: the change is in another database, and must not happen if the record cannot be written.
            $this->audit('settings.updated', $this->identity->tenantId(), $before, $data);
            $this->tenant()->update([...$data, 'updated_at' => now()]);

            return response()->noContent();
        });
    }

    private function tenant(): Builder
    {
        return $this->identity->db()->table('tenants')->where('id', $this->identity->tenantId());
    }
}
