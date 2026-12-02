<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TextBee
{
    public function sendVerificationCode(string $phone, string $code): bool
    {
        $apiKey = config('services.textbee.api_key');

        if (blank($apiKey)) {
            return false;
        }

        $payload = [
            'recipients' => [$phone],
            'message' => "رمز التحقق لمكتبتنا: {$code}",
        ];

        if (filled($deviceId = config('services.textbee.device_id'))) {
            $payload['deviceId'] = $deviceId;
        }

        try {
            $response = Http::acceptJson()
                ->withHeader('x-api-key', $apiKey)
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->post('https://api.textbee.dev/api/v1/gateway/send-sms', $payload);
        } catch (ConnectionException) {
            return false;
        }

        return $response->successful() && $response->json('data.success') === true;
    }
}
