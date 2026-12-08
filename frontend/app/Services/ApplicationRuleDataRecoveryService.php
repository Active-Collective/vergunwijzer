<?php

namespace App\Services;

use App\Exceptions\QuickScanRequestFailed;
use App\Models\Application;
use Carbon\CarbonImmutable;

final class ApplicationRuleDataRecoveryService
{
    public const COMPLETE = 'complete';

    public const MANUAL_REVIEW = 'manual_review';

    public const NOT_APPLICABLE = 'not_applicable';

    public const PENDING = 'pending';

    public const RETRY_WAIT = 'retry_wait';

    /** @var list<int> */
    private const TEMPORARY_BACKOFF_MINUTES = [15, 60, 360, 1440];

    /**
     * Statussen waarbij de aanvraag is ingetrokken of afgebroken. De DSO-bron geeft hiervoor soms een
     * 404 (source_not_found; altijd bij "ingetrokken (aanvrager)"), maar vaak ook nog gewoon de aanvraag.
     * We proberen het daarom eerst; pas een 404 maakt de aanvraag "niet van toepassing".
     *
     * @var list<string>
     */
    private const WITHDRAWN_APPLICATION_STATUSES = [
        'aborted',
        'afgebroken',
        'geannuleerd',
        'ingetrokken',
        'ingetrokken (aanvrager)',
        'withdrawn',
    ];

    public function markPending(Application $application): void
    {
        $this->persist($application, [
            'rule_data_recovery_status' => self::PENDING,
            'rule_data_retry_at' => null,
        ]);
    }

    public function markResult(Application $application, string $resultStatus): void
    {
        $status = $resultStatus === 'complete'
            ? self::COMPLETE
            : self::MANUAL_REVIEW;

        $this->persist($application, [
            'rule_data_recovery_status' => $status,
            'rule_data_recovery_attempts' => 0,
            'rule_data_retry_at' => null,
            'rule_data_last_error_code' => null,
            'rule_data_last_error_at' => null,
        ]);
    }

    public function markNotApplicable(Application $application): void
    {
        $this->persist($application, [
            'rule_data_recovery_status' => self::NOT_APPLICABLE,
            'rule_data_retry_at' => null,
        ]);
    }

    public function recordFailure(
        Application $application,
        QuickScanRequestFailed $exception,
    ): bool {
        $attempts = ((int) $application->rule_data_recovery_attempts) + 1;
        $errorCode = $exception->errorCode
            ?? $this->fallbackErrorCode($exception->statusCode);
        if ($this->isWithdrawn($application) && $this->isSourceNotFound($errorCode, $exception->statusCode)) {
            $this->persist($application, [
                'rule_data_recovery_status' => self::NOT_APPLICABLE,
                'rule_data_recovery_attempts' => $attempts,
                'rule_data_retry_at' => null,
                'rule_data_last_error_code' => $errorCode,
                'rule_data_last_error_at' => now(),
            ]);

            // Verwacht bij een ingetrokken aanvraag: niet naar Sentry.
            return false;
        }

        [$status, $retryAt] = $this->failureState(
            $attempts,
            $errorCode,
            $exception->statusCode,
            $exception->retryable,
        );

        $this->persist($application, [
            'rule_data_recovery_status' => $status,
            'rule_data_recovery_attempts' => $attempts,
            'rule_data_retry_at' => $retryAt,
            'rule_data_last_error_code' => $errorCode,
            'rule_data_last_error_at' => now(),
        ]);

        // Een eenmalige haperingen van de bron (503) herstelt zichzelf met de volgende poging en hoeft niet naar Sentry.
        // Melden: bij de tweede mislukte poging, bij een definitieve fout (handmatige controle), en direct bij een
        // uitgeput verzoekbudget.
        return $attempts >= 2 || $status === self::MANUAL_REVIEW || $errorCode === 'request_budget_exhausted';
    }

    public function isWithdrawn(Application $application): bool
    {
        $status = strtolower(trim((string) $application->status));

        return in_array($status, self::WITHDRAWN_APPLICATION_STATUSES, true);
    }

    /**
     * True wanneer de DSO-bron voor deze aanvraag een 404 gaf (bevestigd, niet afgeleid uit de status):
     * er is niets op te halen en de ophaalknop kan uit.
     */
    public function isSourceGone(Application $application): bool
    {
        return $application->rule_data_recovery_status === self::NOT_APPLICABLE
            && $application->rule_data_last_error_code === 'source_not_found';
    }

    private function isSourceNotFound(string $errorCode, ?int $statusCode): bool
    {
        return $statusCode === 404 || $errorCode === 'source_not_found';
    }

    private function failureState(
        int $attempts,
        string $errorCode,
        ?int $statusCode,
        ?bool $retryable,
    ): array {
        if ($errorCode === 'request_budget_exhausted') {
            return $attempts === 1
                ? [self::RETRY_WAIT, CarbonImmutable::now()->addHours(6)]
                : [self::MANUAL_REVIEW, null];
        }

        if ($retryable === false || $this->isPermanentFailure($errorCode, $statusCode)) {
            return [self::MANUAL_REVIEW, null];
        }

        if ($this->isTemporaryFailure($errorCode, $statusCode, $retryable)) {
            $delay = self::TEMPORARY_BACKOFF_MINUTES[$attempts - 1] ?? null;

            return $delay === null
                ? [self::MANUAL_REVIEW, null]
                : [self::RETRY_WAIT, CarbonImmutable::now()->addMinutes($delay)];
        }

        return [self::MANUAL_REVIEW, null];
    }

    private function isPermanentFailure(string $errorCode, ?int $statusCode): bool
    {
        return $statusCode === 404 || in_array($errorCode, [
            'application_not_found',
            'empty_xml',
            'invalid_xml',
            'missing_project_location',
            'source_not_found',
            'unsupported_location_geometry',
            'xml_required',
        ], true);
    }

    private function isTemporaryFailure(
        string $errorCode,
        ?int $statusCode,
        ?bool $retryable,
    ): bool {
        return $retryable === true
            || $statusCode === null
            || $statusCode === 429
            || (is_int($statusCode) && $statusCode >= 500)
            || in_array($errorCode, [
                'invalid_quickscan_response',
                'rate_limited',
                'upstream_error',
                'upstream_timeout',
            ], true);
    }

    private function fallbackErrorCode(?int $statusCode): string
    {
        return match (true) {
            $statusCode === 404 => 'source_not_found',
            $statusCode === 429 => 'rate_limited',
            is_int($statusCode) && $statusCode >= 500 => 'upstream_error',
            default => 'quickscan_request_failed',
        };
    }

    private function persist(Application $application, array $attributes): void
    {
        $application->forceFill($attributes);

        if ($application->exists) {
            $application->saveQuietly();
        }
    }
}
