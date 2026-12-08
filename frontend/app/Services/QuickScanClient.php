<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class QuickScanClient
{
    public static function baseUrl(): string
    {
        $url = rtrim((string) config('services.quickscan.url'), '/');
        if (! str_starts_with($url, 'http')) {
            $url = 'https://'.$url;
        }

        return $url.'/';
    }

    public static function headers(array $headers = []): array
    {
        $baseHeaders = [
            'x-api-key' => (string) config('services.quickscan.api_key'),
        ];

        $clientId = config('services.quickscan.cf_access_client_id');
        $clientSecret = config('services.quickscan.cf_access_client_secret');

        if (! empty($clientId) && ! empty($clientSecret)) {
            $baseHeaders['CF-Access-Client-Id'] = (string) $clientId;
            $baseHeaders['CF-Access-Client-Secret'] = (string) $clientSecret;
        }

        return array_merge($baseHeaders, $headers);
    }

    /**
     * Alleen voor tests: vervangt het transport van de Guzzle-clients.
     *
     * @var (callable(\Psr\Http\Message\RequestInterface, array<string, mixed>): mixed)|null
     */
    public static $handler = null;

    public static function guzzle(float $timeout, array $headers = []): Client
    {
        return new Client(array_filter([
            'base_uri' => self::baseUrl(),
            'timeout' => $timeout,
            'headers' => self::headers($headers),
            'handler' => self::$handler,
        ]));
    }

    public static function http(float $timeout, array $headers = []): PendingRequest
    {
        return Http::withHeaders(self::headers($headers))->timeout($timeout);
    }
}
