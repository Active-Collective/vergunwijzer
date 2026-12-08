<?php

namespace App\Services;

use App\Models\Application;
use App\ValueObjects\ApplicationRuleDataReviewStatus;
use Illuminate\Support\Facades\Storage;

final class ApplicationRuleDataReviewService
{
    public const LEGACY_PLAN_NOT_DIGITIZED = 'legacy_plan_not_digitized';

    public const RULE_DATA_UNAVAILABLE = 'rule_data_unavailable';

    public const UPSTREAM_DATA_INCOMPLETE = 'upstream_data_incomplete';

    /**
     * Handmatige toets by design (bijv. een gebied met een analoog plan): de regeldata is volledig, de toets gebeurt
     * op papier. Opnieuw ophalen levert niets op. Ontbrekende of onvolledige data is dat niet.
     */
    public function isManualByDesign(Application $application): bool
    {
        $status = $this->resolve($application);

        return $status->requiresManualCheck
            && $status->hasReason(self::LEGACY_PLAN_NOT_DIGITIZED)
            && ! $status->hasReason(self::UPSTREAM_DATA_INCOMPLETE)
            && ! $status->hasReason(self::RULE_DATA_UNAVAILABLE);
    }

    public function resolve(Application $application): ApplicationRuleDataReviewStatus
    {
        $path = $application->rule_data_path;

        if (
            empty($path)
            || ! Storage::disk('local')->exists($path)
            || Storage::disk('local')->size($path) === 0
        ) {
            return new ApplicationRuleDataReviewStatus(
                true,
                [self::RULE_DATA_UNAVAILABLE],
                [],
            );
        }

        $ruleData = json_decode(Storage::disk('local')->get($path), true);

        if (! is_array($ruleData)) {
            return new ApplicationRuleDataReviewStatus(
                true,
                [self::RULE_DATA_UNAVAILABLE],
                [],
            );
        }

        $requiresManualCheck = (bool) ($ruleData['requires_manual_check'] ?? false);
        $resultStatus = is_string($ruleData['result_status'] ?? null)
            ? $ruleData['result_status']
            : null;
        $adviceEligible = $ruleData['advice_eligible'] ?? null;
        $errors = is_array($ruleData['errors'] ?? null) ? $ruleData['errors'] : [];
        $rawReasons = $ruleData['manual_check_reasons'] ?? [];
        if (! is_array($rawReasons)) {
            $rawReasons = [];
        }
        $reasons = array_values(array_unique(array_filter(
            $rawReasons,
            fn (mixed $reason): bool => is_string($reason) && $reason !== '',
        )));

        if ($errors !== [] && ! in_array(self::UPSTREAM_DATA_INCOMPLETE, $reasons, true)) {
            $reasons[] = self::UPSTREAM_DATA_INCOMPLETE;
        }

        if (
            in_array($resultStatus, ['partial_manual', 'unusable'], true)
            || $adviceEligible === false
        ) {
            $requiresManualCheck = true;
            if (! in_array(self::UPSTREAM_DATA_INCOMPLETE, $reasons, true)) {
                $reasons[] = self::UPSTREAM_DATA_INCOMPLETE;
            }
        }

        if ($requiresManualCheck && $reasons === []) {
            $reasons[] = self::LEGACY_PLAN_NOT_DIGITIZED;
        }

        return new ApplicationRuleDataReviewStatus(
            $requiresManualCheck || $reasons !== [],
            $reasons,
            $errors,
        );
    }
}
