<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class QuickScanRequestFailed extends RuntimeException
{
    public function __construct(
        public readonly int $applicationId,
        public readonly ?int $statusCode = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $phase = null,
        public readonly ?bool $retryable = null,
        ?Throwable $previous = null,
    ) {
        $status = $statusCode === null ? '' : " with HTTP status {$statusCode}";
        $code = $errorCode === null ? '' : " ({$errorCode})";

        parent::__construct(
            "QuickScan request failed for application {$applicationId}{$status}{$code}",
            0,
            $previous,
        );
    }
}
