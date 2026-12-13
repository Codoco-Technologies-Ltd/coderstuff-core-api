<?php

namespace App\Modules\Core\Identity\Http;

use Illuminate\Http\JsonResponse;

/** An error in the shape the clients read: message, code, errors by field. */
class Problem
{
    public static function response(int $status, string $code, string $message, ?string $field = null): JsonResponse
    {
        $text = __("identity.{$message}");

        return new JsonResponse([
            'message' => $text,
            'code' => $code,
            'errors' => $field === null ? (object) [] : [$field => [$text]],
        ], $status);
    }
}
