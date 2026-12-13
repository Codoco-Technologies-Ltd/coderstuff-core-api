<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class IsolationTest extends TestCase
{
    use DatabaseMigrations;

    private string $a;

    private string $b;

    protected function setUp(): void
    {
        parent::setUp();

        // Real Redis: the array store has no key prefix to get wrong.
        config(['cache.default' => 'redis']);

        $this->a = $this->company('a', 't_test_a');
        $this->b = $this->company('b', 't_test_b');

        foreach ([$this->a => 'note of a', $this->b => 'note of b'] as $id => $body) {
            app(Tenancy::class)->run($id, function () use ($body): void {
                DB::statement('DROP TABLE IF EXISTS notes');
                DB::statement('CREATE TABLE notes (body text NOT NULL)');
                DB::table('notes')->insert(['body' => $body]);
                Cache::forget('key');
                Storage::delete('file.txt');
            });
        }
        Cache::forget('key');

        Route::middleware('tenant')->get('/_test/note', fn () => ['body' => DB::table('notes')->value('body')]);
    }

    public function test_each_address_reads_its_own_database(): void
    {
        $this->get('http://a.example.test/_test/note')->assertOk()->assertExactJson(['body' => 'note of a']);
        $this->get('http://b.example.test/_test/note')->assertOk()->assertExactJson(['body' => 'note of b']);
        $this->assertNull(app(Tenancy::class)->id());
    }

    public function test_nothing_but_the_address_chooses_the_company(): void
    {
        $this->get("http://a.example.test/_test/note?tenant_id={$this->b}&host=b.example.test", [
            'X-Forwarded-Host' => 'b.example.test', 'X-Tenant' => $this->b, 'X-Tenant-Id' => $this->b,
        ])->assertOk()->assertExactJson(['body' => 'note of a']);
    }

    public function test_an_address_without_a_usable_company_is_not_found(): void
    {
        $this->get('http://nobody.example.test/_test/note')->assertNotFound();

        foreach (['requested', 'on_review', 'rejected', 'cancelled', 'deleted'] as $state) {
            DB::table('tenants')->where('id', $this->a)->update(['state' => $state]);
            $this->get('http://a.example.test/_test/note')->assertNotFound();
        }

        DB::table('tenants')->where('id', $this->a)->update(['state' => 'suspended']);
        $this->get('http://a.example.test/_test/note')->assertOk();

        DB::table('domains')->where('tenant_id', $this->a)->update(['verified_at' => null]);
        $this->get('http://a.example.test/_test/note')->assertNotFound();

        DB::table('tenants')->where('id', $this->b)->update(['database_name' => null]);
        $this->get('http://b.example.test/_test/note')->assertNotFound();
    }

    public function test_there_is_no_tenant_connection_without_a_company(): void
    {
        $this->assertSame('pgsql', DB::getDefaultConnection());
        $this->expectException(InvalidArgumentException::class);

        DB::connection('tenant')->select('select 1');
    }

    public function test_cache_files_and_limits_are_separate(): void
    {
        $tenancy = app(Tenancy::class);
        $tenancy->run($this->a, function (): void {
            Cache::put('key', 'a');
            Storage::put('file.txt', 'a');
            RateLimiter::hit('sign-in');
        });

        $this->assertNull(Cache::get('key'));
        $this->assertFalse(Storage::exists('file.txt'));

        $tenancy->run($this->b, function (): void {
            $this->assertNull(Cache::get('key'));
            $this->assertFalse(Storage::exists('file.txt'));
            $this->assertSame(0, RateLimiter::attempts('sign-in'));
        });

        $tenancy->run($this->a, function (): void {
            $this->assertSame('a', Cache::get('key'));
            $this->assertSame('a', Storage::get('file.txt'));
            $this->assertStringContainsString("tenants/{$this->a}/", Storage::path('file.txt'));
            RateLimiter::clear('sign-in');
        });
    }

    public function test_a_queued_job_runs_in_the_company_that_sent_it(): void
    {
        config(['queue.default' => 'redis']);
        $queue = 'test-'.uniqid();

        app(Tenancy::class)->run($this->a, function () use ($queue): void {
            WriteNote::dispatch('from job')->onQueue($queue);
        });
        Artisan::call('queue:work', ['--once' => true, '--queue' => $queue]);

        $this->assertNull(app(Tenancy::class)->id());
        app(Tenancy::class)->run($this->a, fn () => $this->assertSame(2, DB::table('notes')->count()));
        app(Tenancy::class)->run($this->b, fn () => $this->assertSame(1, DB::table('notes')->count()));
    }

    public function test_an_immediate_job_leaves_the_current_company_in_place(): void
    {
        app(Tenancy::class)->run($this->a, function (): void {
            WriteNote::dispatchSync('now');
            $this->assertSame($this->a, app(Tenancy::class)->id());

            try {
                WriteNote::dispatchSync('fail');
            } catch (RuntimeException) {
                // Expected: the job throws.
            }
            $this->assertSame($this->a, app(Tenancy::class)->id());
        });
    }

    public function test_no_work_is_done_for_a_company_that_is_gone_or_not_approved(): void
    {
        foreach (['requested', 'on_review', 'rejected', 'deleted'] as $state) {
            DB::table('tenants')->where('id', $this->a)->update(['state' => $state]);

            $entered = 0;
            foreach ([fn () => WriteNote::dispatchSync('late'), fn () => app(Tenancy::class)->run($this->a, fn () => null)] as $work) {
                try {
                    $work();
                    $entered++;
                } catch (RuntimeException) {
                    $this->assertNull(app(Tenancy::class)->id());
                }
            }
            $this->assertSame(0, $entered, "Entered a company in state {$state}.");
        }

        // A cancelled company still gets background work, such as its data export.
        DB::table('tenants')->where('id', $this->a)->update(['state' => 'cancelled']);
        app(Tenancy::class)->run($this->a, fn () => $this->assertSame(1, DB::table('notes')->count()));
    }

    public function test_a_waiting_job_does_not_run_once_its_company_is_deleted(): void
    {
        config(['queue.default' => 'redis']);
        $queue = 'test-'.uniqid();
        app(Tenancy::class)->run($this->a, function () use ($queue): void {
            WriteNote::dispatch('late')->onQueue($queue);
        });

        DB::table('tenants')->where('id', $this->a)->update(['state' => 'deleted']);
        Artisan::call('queue:work', ['--once' => true, '--queue' => $queue]);
        DB::table('tenants')->where('id', $this->a)->update(['state' => 'active']);

        app(Tenancy::class)->run($this->a, fn () => $this->assertSame(1, DB::table('notes')->count()));
    }

    public function test_company_cannot_change_in_the_middle_of_a_transaction(): void
    {
        app(Tenancy::class)->run($this->a, function (): void {
            DB::transaction(function (): void {
                $switched = true;
                try {
                    app(Tenancy::class)->run($this->b, fn () => null);
                } catch (RuntimeException) {
                    $switched = false;
                }
                $this->assertFalse($switched, 'Switched inside a transaction.');
                DB::table('notes')->insert(['body' => 'kept']);
            });
            $this->assertSame(2, DB::table('notes')->count());
        });
    }

    public function test_logs_name_the_company(): void
    {
        $seen = [];
        Event::listen(function (MessageLogged $event) use (&$seen): void {
            $seen[] = $event->context['tenant_id'] ?? null;
        });

        app(Tenancy::class)->run($this->a, fn () => Log::info('inside'));
        Log::info('outside');

        $this->assertSame([$this->a, null], $seen);
    }

    private function company(string $slug, string $database): string
    {
        if (DB::table('pg_database')->where('datname', $database)->doesntExist()) {
            DB::statement("CREATE DATABASE {$database}");
        }

        $id = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'state' => 'active', 'database_name' => $database,
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
        DB::table('domains')->insert([
            'tenant_id' => $id, 'host' => "{$slug}.example.test", 'kind' => 'subdomain', 'verified_at' => now(),
        ]);

        return $id;
    }
}

class WriteNote implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $body) {}

    public function handle(): void
    {
        if ($this->body === 'fail') {
            throw new RuntimeException('job failed');
        }

        DB::table('notes')->insert(['body' => $this->body]);
    }
}
