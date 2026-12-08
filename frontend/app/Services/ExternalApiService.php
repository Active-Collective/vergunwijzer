<?php

namespace App\Services;

use App\Exceptions\QuickScanRequestFailed;
use App\Support\DsoAanvraag;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ExternalApiService
{
    /**
     * HTTP client instance.
     *
     * @var Client
     */
    protected $client;

    /**
     * ExternalApiService constructor.
     */
    public function __construct()
    {
        $this->client = QuickScanClient::guzzle(180.0);
    }

    /**
     * Haalt de eerste set details op voor een application.
     *
     * @return array<mixed>|bool
     */
    public function fetchApplicationRuleData(int $applicationId, string $path_to_xml_file): array|bool
    {

        // debug log

        try {
            $xmlContent = Storage::disk('local')->get($path_to_xml_file);
            if (trim($xmlContent) === '') {
                throw new QuickScanRequestFailed(
                    $applicationId,
                    400,
                    'empty_xml',
                    'input_validation',
                    false,
                );
            }

            $multipart = [
                [
                    'name' => 'xml_file',
                    'contents' => $xmlContent,
                    'filename' => basename($path_to_xml_file),
                ],
                [
                    'name' => 'instellingen',
                    'contents' => json_encode(QuickScanInstellingen::envelop(), JSON_UNESCAPED_UNICODE),
                ],
            ];

            $response = $this->client->request('POST', 'get_regelteksten', [
                'multipart' => $multipart,
                'http_errors' => false,
            ]);
            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();

            // debug log

            // debug log response
            //            Log::debug($response->getBody()->getContents());

            // check if the response is successful
            if ($statusCode !== 200) {
                throw $this->quickScanFailure(
                    $applicationId,
                    $statusCode,
                    $body,
                );
            }

            $data = json_decode($body, true);
            if (! is_array($data)) {
                throw new QuickScanRequestFailed(
                    $applicationId,
                    $statusCode,
                    'invalid_quickscan_response',
                    'response_decode',
                    true,
                );
            }

            return $data;
        } catch (GuzzleException $e) {
            $statusCode = $e instanceof RequestException
                ? $e->getResponse()?->getStatusCode()
                : null;

            throw $this->quickScanFailure(
                $applicationId,
                $statusCode,
                $e instanceof RequestException
                    ? (string) $e->getResponse()?->getBody()
                    : null,
                $e,
            );
        }
    }

    /**
     * Haalt aanvullende details op voor een application.
     */
    public function fetchAdditionalApplicationDetails(
        int $applicationDsoNumber,
        ?int $applicationId = null,
    ): string|bool {
        $failureApplicationId = $applicationId ?? $applicationDsoNumber;

        try {
            // Indien nodig kan $details gebruikt worden als query parameter of in de body
            $response = $this->client->request('GET', 'aanvraag/'.$applicationDsoNumber, [
                'http_errors' => false,
            ]);
            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();
            $res_data = json_decode($body, true);

            if ($statusCode !== 200) {
                throw $this->quickScanFailure(
                    $failureApplicationId,
                    $statusCode,
                    $body,
                );
            }

            // debug log

            if (! is_array($res_data) || ! is_string($res_data['xml_content'] ?? null)) {
                throw new QuickScanRequestFailed(
                    $failureApplicationId,
                    $statusCode,
                    'invalid_quickscan_response',
                    'application_details',
                    true,
                );
            }

            if (trim($res_data['xml_content']) === '') {
                throw new QuickScanRequestFailed(
                    $failureApplicationId,
                    $statusCode,
                    'empty_xml',
                    'application_details',
                    false,
                );
            }

            //            $data = json_decode($res_data, true);

            return $res_data['xml_content'];
        } catch (GuzzleException $e) {
            $statusCode = $e instanceof RequestException
                ? $e->getResponse()?->getStatusCode()
                : null;

            throw $this->quickScanFailure(
                $failureApplicationId,
                $statusCode,
                $e instanceof RequestException
                    ? (string) $e->getResponse()?->getBody()
                    : null,
                $e,
            );
        }
    }

    private function quickScanFailure(
        int $applicationId,
        ?int $statusCode,
        ?string $body = null,
        ?\Throwable $previous = null,
    ): QuickScanRequestFailed {
        $payload = is_string($body) ? json_decode($body, true) : null;
        $error = is_array($payload['errors'][0] ?? null)
            ? $payload['errors'][0]
            : [];

        return new QuickScanRequestFailed(
            $applicationId,
            $statusCode,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['phase'] ?? null) ? $error['phase'] : null,
            is_bool($error['retryable'] ?? null) ? $error['retryable'] : null,
            $previous,
        );
    }

    /**
     * De aanvraag die naar de quick-scan gaat, opgebouwd uit het advies-invoer en de regels van de aanvraag.
     * False als er geen relevante regels zijn. Zonder netwerkaanroep (ook voor het opnieuw opbouwen van oudere adviezen).
     */
    public function bouwAdviesAanvraag(
        $application,
        $applicationDetails,
        $model,
        $extraInformation = '',
        $category = '',
        $constructionDesignation = [],
        bool $isAdditionMainBuilding = false,
        bool $isMainBuilding = false,
        ?array $dakkapelMaten = null,
        bool $explicitArticles = false,
        ?array $planArtikelen = null,
        ?array $vergunningvrij = null,
    ): array|false {
        $rules = json_decode($application->relevant_rules, true);
        $relevantRules = [];
        foreach ($rules as $key => $rule) {
            $relevantRules[$key] = $rule['regels'];
        }

        // Door de behandelaar gekozen artikelen niet nogmaals op titel filteren.
        $relevantRulesFiltered = $explicitArticles
            ? $relevantRules
            : $this->filterRelevantRules($relevantRules, $isAdditionMainBuilding, $isMainBuilding, (string) $category);

        if (empty($relevantRulesFiltered)) {
            Log::error("Geen relevante regels gevonden voor application {$application->id}");

            return false;
        }
        $originalApplicationDetails = json_decode($application->application_details)->vx_project->vx_omschrijving ?? '';
        $applicationDetails = str_replace(',', '.', $applicationDetails);
        $street = "straat: {$application->street}, huisnummer: {$application->house_number}";

        $applicationDetails = "$applicationDetails  $street";
        // Antwoorden uit het DSO-aanvraagformulier (werkzaamheden, waar gebouwd, inhoud, bijlagen).
        // Alleen decimale komma's omzetten; komma's in tekst ("Aanbouw, uitbouw") blijven staan.
        $dso = preg_replace('/(\d),(\d)/', '$1.$2', DsoAanvraag::voor($application));
        if ($dso !== '') {
            $applicationDetails .= "\nAanvraagformulier (DSO):\n$dso";
        }
        if (($toelichting = DsoAanvraag::toelichting($application)) !== '') {
            $applicationDetails .= "\nToelichting van de aanvrager:\n$toelichting";
        }

        // Ook algemene types als 'twee-aaneen' meesturen: 13.2.2 a toetst daarop
        // ("bestaande breedte niet vergroten"). Quick-scan toetst per onderdeel, dus een
        // niet-passende aanduiding maakt alleen dat onderdeel niet van toepassing.
        $specificConstructionDesignation = array_values((array) $constructionDesignation);

        $aanvraag = [
            'relevant_rules' => json_encode($relevantRulesFiltered, JSON_UNESCAPED_UNICODE),
            'application_details' => $applicationDetails,
            'original_application_details' => $originalApplicationDetails,
            'model' => $model,
            'extra_information' => $extraInformation,
            'construction_designation' => $specificConstructionDesignation,
            'measurements' => $dakkapelMaten,
            // Artikel 1 en 2 van het plan: begrippen en wijze van meten.
            'plan_artikelen' => $planArtikelen ?: null,
            // Vergunningvrij bouwen: de artikelen en wat quick-scan nodig heeft om ze te toetsen.
            'vergunningvrij' => $vergunningvrij,
        ];

        return $aanvraag;
    }

    /** De aanvraag van de laatste generateAdvice()-aanroep, zoals naar de quick-scan gestuurd. */
    private ?array $laatsteAdviesAanvraag = null;

    public function laatsteAdviesAanvraag(): ?array
    {
        return $this->laatsteAdviesAanvraag;
    }

    /**
     * De meta (gebruikt model en prompt-versies) uit het antwoord van de quick-scan op de laatste generateAdvice();
     * null als de quick-scan die niet meegeeft (oudere versie) of er nog geen advies was.
     *
     * @var array{model?: string, prompt_versies?: array<string, int>}|null
     */
    private ?array $laatsteAdviesMeta = null;

    /** @return array{model?: string, prompt_versies?: array<string, int>}|null */
    public function laatsteAdviesMeta(): ?array
    {
        return $this->laatsteAdviesMeta;
    }

    public function generateAdvice(
        $application,
        $applicationDetails,
        $model,
        $extraInformation = '',
        $category = '',
        $constructionDesignation = [],
        bool $isAdditionMainBuilding = false,
        ?string $cancelCacheKey = null,
        bool $isMainBuilding = false,
        ?array $dakkapelMaten = null,
        bool $explicitArticles = false,
        ?array $planArtikelen = null,
        ?array $vergunningvrij = null,
    ): ?string {

        $this->laatsteAdviesMeta = null;

        // Create new client as headers are immutable
        $client = QuickScanClient::guzzle(600.0, ['content-type' => 'application/json']);

        try {
            $aanvraag = $this->bouwAdviesAanvraag(
                $application, $applicationDetails, $model, $extraInformation, $category, $constructionDesignation,
                $isAdditionMainBuilding, $isMainBuilding, $dakkapelMaten, $explicitArticles, $planArtikelen, $vergunningvrij,
            );
            if ($aanvraag === false) {
                return null;
            }
            // Bewaren bij het advies (feedback): precies wat naar de quick-scan ging.
            $this->laatsteAdviesAanvraag = $aanvraag;

            // Stap 1: POST → verwacht 202 + job_id
            // De instellingen horen niet bij de bewaarde aanvraag (feedback), alleen bij het verzenden.
            $postResponse = $client->request('POST', 'generate_advice', [
                'body' => json_encode($aanvraag + ['instellingen' => QuickScanInstellingen::envelop()]),
            ]);

            $postStatus = $postResponse->getStatusCode();
            $postBody = json_decode($postResponse->getBody()->getContents(), true);

            // Backward-compat: als de API direct 200 + advice teruggeeft
            if ($postStatus === 200 && isset($postBody['advice'])) {
                $this->laatsteAdviesMeta = is_array($postBody['meta'] ?? null) ? $postBody['meta'] : null;

                return $postBody['advice'];
            }

            if ($postStatus !== 202 || empty($postBody['job_id'])) {
                Log::error("Onverwacht antwoord van generate_advice voor application {$application->id}", [
                    'status' => $postStatus,
                    'body' => $postBody,
                ]);

                return '';
            }

            $jobId = $postBody['job_id'];

            // Stap 2: polling — elke 5 seconden, max 20 minuten (240 pogingen)
            $pollClient = QuickScanClient::guzzle(10.0);

            $maxAttempts = 240;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                sleep((int) config('services.quickscan.poll_seconds', 5));

                $pollResponse = $pollClient->request('GET', "advice_status/{$jobId}");
                $pollBody = json_decode($pollResponse->getBody()->getContents(), true);
                $pollStatus = $pollBody['status'] ?? 'unknown';

                if ($cancelCacheKey && Cache::get($cancelCacheKey)) {
                    Log::notice("generateAdvice polling gestopt door gebruiker voor application {$application->id}", ['job_id' => $jobId]);

                    return '';
                }

                if ($pollStatus === 'done') {
                    $this->laatsteAdviesMeta = is_array($pollBody['meta'] ?? null) ? $pollBody['meta'] : null;

                    return $pollBody['advice'] ?? '';
                }

                if ($pollStatus === 'error') {
                    Log::error("generateAdvice job fout voor application {$application->id}", [
                        'job_id' => $jobId,
                        'error' => $pollBody['error'] ?? 'onbekend',
                    ]);

                    return '';
                }
            }

            Log::error("generateAdvice polling timeout voor application {$application->id}", ['job_id' => $jobId]);

            return '';

        } catch (\Exception $e) {
            // Geen foutmelding als advies teruggeven; ProcessAdvice markeert de generatie als mislukt.
            Log::error("Fout bij genereren van advies voor application {$application->id}: ".$e->getMessage());

            return null;
        }

    }

    /**
     * AI-voorstel welke artikelen getoetst moeten worden, met een reden per artikel.
     *
     * @return array<string, array{voorstel: bool, reden: string}>|null
     */
    public function proposeArticles(array $artikelen, string $details, string $omschrijving, string $extra, string $model, array $standaard = []): ?array
    {
        $body = json_encode([
            'artikelen' => $artikelen,
            'application_details' => $details,
            'original_application_details' => $omschrijving,
            'extra_information' => $extra,
            'model' => $model,
            'standaard' => array_values($standaard),
            'instellingen' => QuickScanInstellingen::envelop(),
        ], JSON_UNESCAPED_UNICODE);
        try {
            $response = QuickScanClient::guzzle(120.0, ['content-type' => 'application/json'])
                ->request('POST', 'propose_articles', [
                    'body' => $body,
                    'http_errors' => false,
                ]);
            $data = json_decode((string) $response->getBody(), true);
            if ($response->getStatusCode() !== 200 || ! is_array($data['voorstel'] ?? null)) {
                Log::warning('AI-voorstel artikelen mislukt', ['status' => $response->getStatusCode()]);

                return null;
            }

            return $data['voorstel'];
        } catch (\Throwable $e) {
            Log::warning('AI-voorstel artikelen mislukt', ['exception' => $e::class]);

            return null;
        }
    }

    private function filterRelevantRules(
        array $relevantRules,
        bool $isAdditionMainBuilding = false,
        bool $isMainBuilding = false,
        string $activity = '',
    ): array {
        // Bestemmingsomschrijving en "Algemeen" ("uitsluitend gebouwen en bouwwerken")
        // bevatten in de gebruikte plannen geen grenswaarden; ze gaven alleen ruis.
        foreach (array_keys($relevantRules) as $ruleTitle) {
            if (preg_match('/bestemmingsomschrijving|^\S+\s+algemeen$/i', trim($ruleTitle))) {
                unset($relevantRules[$ruleTitle]);
            }
        }

        // Een dakkapel zit altijd op het hoofdgebouw.
        if ($activity === 'dakkapel') {
            foreach (array_keys($relevantRules) as $ruleTitle) {
                if (preg_match('/\b(overige bebouwing|bijbehorende bouwwerken|bijgebouwen)\b/i', $ruleTitle)) {
                    unset($relevantRules[$ruleTitle]);
                }
            }
        }

        $excludedRules = [
            '13.2.4 Gebouwde parkeervoorzieningen',
            '13.3.1 Aan huis verbonden beroep en bedrijf',
            '13.3.2 Bed & Breakfast',
            '12.2.4 Gebouwde parkeervoorzieningen',
            '12.3.1 Aan huis verbonden beroep en bedrijf',
            '12.3.2 Bed & Breakfast',
        ];

        foreach ($excludedRules as $key) {
            if (isset($relevantRules[$key])) {
                unset($relevantRules[$key]);
            }
        }

        // When this is an addition to the main building, remove the hoofdgebouwen
        // articles so the AI focuses on the toevoeging-rules, but keep all other
        // context (12.1 Bestemmingsomschrijving, 12.2.1 Algemeen, etc.) so the AI
        // has enough information to produce a proper assessment.
        if ($isAdditionMainBuilding) {
            foreach (array_keys($relevantRules) as $ruleTitle) {
                if (preg_match('/\bhoofdgebouwen\b/i', $ruleTitle)) {
                    unset($relevantRules[$ruleTitle]);
                }
            }
        } else {
            // In all other cases: exclude addition-to-main-building articles.
            foreach (array_keys($relevantRules) as $ruleTitle) {
                if (preg_match('/toevoeging(?:en)?\s+aan\s+het\s+hoofdgebouw/i', $ruleTitle)) {
                    unset($relevantRules[$ruleTitle]);
                }
            }

            // Vinkje "Hoofdgebouw": een aan- of uitbouw hoort bij het hoofdgebouw, dus niet
            // laten uitwijken naar overige bebouwing / bijbehorende bouwwerken.
            $hasMainBuildingRule = preg_grep('/\bhoofdgebouwen\b/i', array_keys($relevantRules)) !== [];
            if ($isMainBuilding && $hasMainBuildingRule) {
                foreach (array_keys($relevantRules) as $ruleTitle) {
                    if (preg_match('/\b(overige bebouwing|bijbehorende bouwwerken|bijgebouwen)\b/i', $ruleTitle)) {
                        unset($relevantRules[$ruleTitle]);
                    }
                }
            }
        }

        return $relevantRules;
    }
}
