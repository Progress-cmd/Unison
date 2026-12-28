<?php

namespace App\Subsonic\Service;

use Symfony\Component\HttpFoundation\JsonResponse;

// The wrapper every answer of the API comes in. Errors too, with an HTTP status of 200: the apps
// read « status », and take another HTTP status for a server that is down.
// JSON only (f=json): every app of today asks for it, the API's old XML isn't spoken here.
final class Envelope
{
    private const VERSION = '1.16.1';

    // $data: at most one entry, the name of the answer and its content.
    public static function ok(array $data = []): JsonResponse
    {
        return self::wrap('ok', $data);
    }

    public static function error(int $code, string $message): JsonResponse
    {
        return self::wrap('failed', ['error' => ['code' => $code, 'message' => $message]]);
    }

    private static function wrap(string $status, array $data): JsonResponse
    {
        return new JsonResponse(['subsonic-response' => [
            'status' => $status,
            'version' => self::VERSION,
            'type' => 'unison',
            'serverVersion' => '2',
            'openSubsonic' => true,
            ...$data,
        ]]);
    }
}
