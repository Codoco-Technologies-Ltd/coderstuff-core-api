<?php

namespace App\Modules\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController
{
    /** The process answers. It must not depend on anything else, or one outage restarts every replica. */
    public function live(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok']);
    }

    /** The process can serve requests. Errors are logged, never returned to the caller. */
    public function ready(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'redis' => $this->check(fn () => Redis::connection()->command('ping')),
        ];
        $ready = ! in_array('fail', $checks, true);

        return new JsonResponse(['status' => $ready ? 'ok' : 'fail', 'checks' => $checks], $ready ? 200 : 503);
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $e) {
            report($e);

            return 'fail';
        }
    }
}
