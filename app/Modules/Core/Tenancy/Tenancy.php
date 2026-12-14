<?php

namespace App\Modules\Core\Tenancy;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenTelemetry\API\Trace\Span;
use RuntimeException;

/**
 * The only place that decides which company's data the process is working on.
 *
 * Inside a company the default database connection is that company's database, and cache keys, file paths,
 * queued jobs, logs and traces carry its ID. Outside one there is no `tenant` connection at all.
 * Central tables must be queried through the central connection (`pgsql`) by name.
 */
class Tenancy
{
    /** Approved states. A suspended company still answers, so its owner can pay and export. */
    public const SERVED_STATES = ['trial', 'active', 'past_due', 'grace', 'suspended'];

    /** Background work also covers a cancelled company, for its data export before deletion. */
    public const WORKABLE_STATES = [...self::SERVED_STATES, 'cancelled'];

    private ?string $id = null;

    /** @var array{connection: string, cache: string, disks: array<string, ?string>}|null */
    private ?array $central = null;

    /** @phpstan-impure */
    public function id(): ?string
    {
        return $this->id;
    }

    public function initialize(string $tenantId): void
    {
        // Switching to the same company keeps the open connection and any transaction on it.
        if ($tenantId === $this->id) {
            Context::addHidden('tenant_id', $tenantId);

            return;
        }

        // Closing the connection would silently drop an open transaction and its writes.
        if ($this->id !== null && DB::connection('tenant')->transactionLevel() > 0) {
            throw new RuntimeException('Cannot switch company inside a transaction.');
        }

        $this->end();

        // Checked here so that requests, queued jobs and commands cannot differ.
        $database = DB::table('tenants')->where('id', $tenantId)->whereIn('state', self::WORKABLE_STATES)->value('database_name');

        if (! is_string($database) || $database === '') {
            throw new RuntimeException("Tenant {$tenantId} is not available.");
        }

        $connection = DB::getDefaultConnection();
        $this->central = [
            'connection' => $connection,
            'cache' => (string) config('cache.prefix'),
            'disks' => array_map(fn (array $disk): ?string => $disk['root'] ?? null, config('filesystems.disks')),
        ];
        $this->id = $tenantId;

        // shortcut: every company is on the central server; use tenants.database_server when there is a second one.
        config(['database.connections.tenant' => [
            ...config("database.connections.{$connection}"), 'database' => $database, 'url' => null,
        ]]);
        DB::purge('tenant');
        DB::setDefaultConnection('tenant');

        $this->scope("{$this->central['cache']}tenant:{$tenantId}:", "tenants/{$tenantId}");

        Context::addHidden('tenant_id', $tenantId);
        Log::shareContext(['tenant_id' => $tenantId]);
        Span::getCurrent()->setAttribute('tenant.id', $tenantId);
    }

    public function end(): void
    {
        if ($this->central === null) {
            return;
        }

        DB::setDefaultConnection($this->central['connection']);
        DB::purge('tenant');
        config(['database.connections.tenant' => null]);

        $this->scope($this->central['cache'], null);

        Context::forgetHidden('tenant_id');
        Log::withoutContext(['tenant_id']);
        Log::flushSharedContext();

        $this->id = $this->central = null;
    }

    /**
     * Note: a job dispatched in the callback must not be returned from it, or it is queued after the company
     * is left. Write `function () { Job::dispatch(); }`, not `fn () => Job::dispatch()`.
     */
    public function run(string $tenantId, Closure $callback): mixed
    {
        $previous = $this->id;
        $this->initialize($tenantId);

        try {
            return $callback();
        } finally {
            $previous === null ? $this->end() : $this->initialize($previous);
        }
    }

    /**
     * The companies that are set up. The address is made last: until then provisioning still works on the database.
     *
     * @return Collection<int, object{id: string, slug: string}>
     */
    public function provisioned(): Collection
    {
        /** @var Collection<int, object{id: string, slug: string}> */
        return DB::table('tenants')->whereIn('state', self::WORKABLE_STATES)
            ->whereExists(fn ($query) => $query->from('domains')->whereColumn('domains.tenant_id', 'tenants.id'))
            ->orderBy('slug')->get(['id', 'slug']);
    }

    /** Separate cache keys and file paths. Raw `Redis::` calls are not covered: use the cache. */
    private function scope(string $cachePrefix, ?string $folder): void
    {
        config(['cache.prefix' => $cachePrefix]);

        foreach (array_unique(array_filter([config('cache.default'), config('cache.limiter')])) as $name) {
            $store = Cache::store($name)->getStore();
            // Change the store in place where possible: the rate limiter and others keep a reference to it.
            method_exists($store, 'setPrefix') ? $store->setPrefix($cachePrefix) : Cache::forgetDriver($name);
        }

        // The root works for local and S3 disks alike.
        foreach ($this->central['disks'] ?? [] as $disk => $root) {
            $scoped = $root === null || $root === '' ? $folder : rtrim($root, '/')."/{$folder}";
            config(["filesystems.disks.{$disk}.root" => $folder === null ? $root : $scoped]);
            Storage::forgetDisk($disk);
        }
    }
}
