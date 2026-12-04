<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class KadolabSmsProvider
{
    public function send(#[\SensitiveParameter] string $token, string $phone, string $message): array
    {
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()
                ->withoutRedirecting()->connectTimeout(5)->timeout(15)
                ->post(config('sms.providers.kadolab.endpoint'), [
                    'phoneNumbers' => [$phone],
                    'message' => $message,
                ]);
        } catch (ConnectionException) {
            return ['unknown', 'connection', null];
        }

        $code = $response->status();
        // These HTTP statuses explicitly describe acceptance or an empty successful response.
        if (in_array($code, [202, 204], true) && $response->body() === '') {
            return ['accepted', null, $code];
        }
        if ($response->successful()) {
            $body = strlen($response->body()) <= 16384 ? $response->json() : null;

            return is_array($body) && $body !== [] ? ['accepted', null, $code] : ['unknown', 'response', $code];
        }

        return match ($code) {
            401 => ['failed', 'unauthorized', $code],
            403 => ['failed', 'forbidden', $code],
            429 => ['failed', 'rate_limited', $code],
            400, 404, 405, 413, 415, 422 => ['failed', 'rejected', $code],
            default => ['unknown', 'response', $code],
        };
    }
}
