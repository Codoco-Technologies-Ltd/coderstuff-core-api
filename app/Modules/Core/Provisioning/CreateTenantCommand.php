<?php

namespace App\Modules\Core\Provisioning;

use App\Modules\Core\Identity\Links;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Adds a company by hand, already approved. Sign-up through the API is a separate path. */
class CreateTenantCommand extends Command
{
    /** Addresses the platform needs for itself. */
    private const RESERVED_SLUGS = ['www', 'api', 'app', 'admin', 'console', 'grafana', 'mail', 'status'];

    protected $signature = 'tenant:create {slug} {name} {email : Owner email} {--owner= : Owner name}
        {--country=BD} {--currency=BDT} {--timezone=Asia/Dhaka} {--locale=en} {--plan=standard : Plan code}';

    protected $description = 'Create an approved company with its owner, then provision it';

    public function handle(): int
    {
        $input = [...$this->arguments(), ...$this->options()];
        $validator = Validator::make($input, [
            'slug' => ['required', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', 'not_in:'.implode(',', self::RESERVED_SLUGS), 'unique:tenants,slug'],
            'name' => ['required', 'max:200'],
            'email' => ['required', 'email', 'max:254'],
            'owner' => ['nullable', 'max:200'],
            'country' => ['required', 'regex:/^[A-Z]{2}$/'],
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['required', 'timezone:all'],
            'locale' => ['required', 'max:16'],
            'plan' => ['required', 'exists:plans,code'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        /** @var string $slug */
        $slug = $input['slug'];

        $tenantId = DB::transaction(function () use ($input): string {
            $tenantId = (string) DB::table('tenants')->insertGetId([
                'slug' => $input['slug'], 'name' => $input['name'], 'state' => 'trial',
                'country_code' => $input['country'], 'currency_code' => $input['currency'],
                'timezone' => $input['timezone'], 'locale' => $input['locale'],
                'plan_id' => DB::table('plans')->where('code', $input['plan'])->value('id'),
            ]);
            DB::table('tenant_state_changes')->insert([
                'tenant_id' => $tenantId, 'to_state' => 'trial', 'actor_type' => 'system', 'reason' => 'Created by command.',
            ]);

            // A person who already proved this email keeps their account; anything else gets a new one.
            $accountId = DB::table('accounts')->whereRaw('lower(email) = lower(?)', [$input['email']])
                ->whereNotNull('email_verified_at')->value('id')
                ?? DB::table('accounts')->insertGetId(['name' => $input['owner'] ?? $input['email'], 'email' => $input['email']]);
            DB::table('memberships')->insert([
                'tenant_id' => $tenantId, 'account_id' => $accountId, 'login_email' => $input['email'], 'is_owner' => true,
            ]);

            return $tenantId;
        });

        try {
            ProvisionTenant::dispatchSync($tenantId);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $this->line("The company exists. Fix the cause, then run: tenant:provision {$slug}");

            return self::FAILURE;
        }

        $this->info("Created {$slug}.".config('tenancy.domain'));

        $accountId = DB::table('memberships')->where('tenant_id', $tenantId)->where('is_owner', true)->value('account_id');

        try {
            app(Links::class)->invite($tenantId, $accountId);
            $this->info('Invitation sent to the owner.');
        } catch (Throwable $e) {
            report($e);
            $this->warn('The invitation was not sent. The owner can ask for it with "forgot password".');
        }

        return self::SUCCESS;
    }
}
