<?php

namespace App\ValueObjects;

final readonly class ApplicationRuleDataReviewStatus
{
    /**
     * @param  array<int, string>  $reasons
     * @param  array<int, mixed>  $errors
     */
    public function __construct(
        public bool $requiresManualCheck,
        public array $reasons,
        public array $errors,
    ) {
    }

    public function hasReason(string $reason): bool
    {
        return in_array($reason, $this->reasons, true);
    }
}
