<?php

namespace App\Services;

use App\Exceptions\InstellingOngeldig;
use App\Exceptions\QuickScanConfigOnbereikbaar;
use App\Models\AppSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Wat de quickscan van de instellingen verwacht (schema) en een controle van een waarde voor het opslaan.
 * De waarden zelf staan in app_settings en gaan bij elke aanvraag mee (zie QuickScanInstellingen).
 * Daarnaast: het standaardmodel en de modellenlijst, die ook in app_settings staan.
 */
class QuickScanConfigClient
{
    public const STANDAARD_MODEL = 'gemma4:e4b';

    private const SCHEMA_CACHE_SECONDEN = 300;

    /**
     * @return list<array{key: string, groep: string, type: string, placeholders: list<string>|null, vorm: array<string, mixed>|null, omschrijving: string|null, titel?: string, stappen?: list<string>, placeholder_uitleg?: array<string, string>}>
     *
     * @throws QuickScanConfigOnbereikbaar
     */
    public function schema(): array
    {
        $cached = Cache::get('quickscan.schema');
        if (is_array($cached)) {
            return $cached;
        }
        $items = array_values(array_filter(
            (array) ($this->verstuur('GET', 'config/schema')['items'] ?? []),
            fn ($item) => is_array($item) && isset($item['key']),
        ));
        Cache::put('quickscan.schema', $items, self::SCHEMA_CACHE_SECONDEN);

        return $items;
    }

    /**
     * Het schema-item van één sleutel, of null als de quickscan die sleutel niet kent of niet bereikbaar is.
     *
     * @return array<string, mixed>|null
     */
    public function schemaVan(string $key): ?array
    {
        try {
            return collect($this->schema())->firstWhere('key', $key);
        } catch (QuickScanConfigOnbereikbaar) {
            return null;
        }
    }

    /**
     * Laat de quickscan één waarde controleren (placeholders, JSON-vorm); er wordt niets opgeslagen.
     *
     * @throws InstellingOngeldig
     * @throws QuickScanConfigOnbereikbaar
     */
    public function valideer(string $key, string $waarde): void
    {
        $this->verstuur('POST', 'config/validate', ['key' => $key, 'value' => $waarde]);
    }

    /**
     * Alleen lezen: of het PKIoverheid-certificaat in de quickscan er is en tot wanneer het geldig is (null: quickscan niet bereikbaar).
     *
     * @return array{aanwezig: bool, geldig_tot?: string, dagen?: int, onderwerp?: string}|null
     */
    public function certificaat(): ?array
    {
        try {
            return Cache::remember('quickscan.certificaat', 3600, function () {
                $data = $this->verstuur('GET', 'config/certificaat');
                if (! isset($data['aanwezig'])) {
                    throw new QuickScanConfigOnbereikbaar('Onverwacht antwoord van de quickscan.');
                }

                return $data;
            });
        } catch (QuickScanConfigOnbereikbaar) {
            return null;
        }
    }

    /**
     * Alleen lezen: is de berichtenbroker bereikbaar met de bewaarde instelling `mq` (of de .env van de quickscan als die niet is
     * ingesteld) en heeft de queue een consumer? Null: quickscan niet bereikbaar. Kort gecachet, want elke controle verbindt met de broker.
     *
     * @return array{bereikbaar: bool, queue_bestaat?: bool, consumers?: int, berichten?: int, fout?: string}|null
     */
    public function mqStatus(): ?array
    {
        $waarde = AppSetting::query()->whereKey('mq')->value('value');
        $mq = is_string($waarde) ? json_decode($waarde, true) : null;
        $body = is_array($mq) ? $mq : [];

        try {
            return Cache::remember('quickscan.mq.status.'.md5((string) json_encode($body)), 30, function () use ($body) {
                // De quickscan wacht zelf maximaal 5 seconden op de broker.
                $data = $this->verstuur('POST', 'config/mq/status', $body, 12.0);
                if (! isset($data['bereikbaar'])) {
                    throw new QuickScanConfigOnbereikbaar('Onverwacht antwoord van de quickscan.');
                }

                return $data;
            });
        } catch (QuickScanConfigOnbereikbaar|InstellingOngeldig) {
            return null;
        }
    }

    /** Het standaardmodel: instelling `llm.model`, anders QUICKSCAN_MODEL, anders de ingebouwde terugval. */
    public function standaardModel(): string
    {
        $model = trim((string) AppSetting::query()->whereKey('llm.model')->value('value'));

        return $model !== '' ? $model : (string) (config('services.quickscan.model') ?: self::STANDAARD_MODEL);
    }

    /**
     * De modellen voor de keuzelijst (`llm.modellen`, een JSON-lijst); altijd met het standaardmodel erbij.
     *
     * @return list<string>
     */
    public function modellen(): array
    {
        $lijst = json_decode((string) AppSetting::query()->whereKey('llm.modellen')->value('value'), true);
        $lijst = is_array($lijst) ? array_values(array_filter($lijst, 'is_string')) : [];

        return array_values(array_unique([$this->standaardModel(), ...$lijst]));
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function verstuur(string $methode, string $pad, ?array $body = null, float $timeout = 5.0): array
    {
        try {
            $http = QuickScanClient::http($timeout, ['Accept' => 'application/json']);
            $url = QuickScanClient::baseUrl().$pad;
            $response = $methode === 'GET' ? $http->get($url) : $http->post($url, $body ?? []);
        } catch (\Throwable $e) {
            throw new QuickScanConfigOnbereikbaar('De quickscan is niet bereikbaar.', 0, $e);
        }

        return $this->verwerk($response);
    }

    /** @return array<string, mixed> */
    private function verwerk(Response $response): array
    {
        if ($response->status() === 422) {
            $data = (array) $response->json();
            throw new InstellingOngeldig(
                (string) ($data['error'] ?? 'De waarde is ongeldig.'),
                array_values((array) ($data['ontbrekend'] ?? [])),
                array_values((array) ($data['onbekend'] ?? [])),
            );
        }
        if ($response->status() === 404) {
            throw new QuickScanConfigOnbereikbaar('Instelling niet gevonden in de quickscan.');
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new QuickScanConfigOnbereikbaar('Onverwacht antwoord van de quickscan (status '.$response->status().').');
        }

        return $response->json();
    }
}
