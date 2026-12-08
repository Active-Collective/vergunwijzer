<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\AppSettingVersion;

/**
 * De instellingen (prompts, teksten, gemeentegegevens, LLM-parameters) die bij elke aanvraag aan de quickscan meegaan.
 * De quickscan bewaart ze niet; hij controleert ze en gebruikt de versies om terug te melden wat er is gebruikt.
 */
final class QuickScanInstellingen
{
    /** @return array<string, array{waarde: string, versie: int|null}> */
    public static function envelop(): array
    {
        $versies = AppSettingVersion::query()->selectRaw('`key`, MAX(id) as laatste')->groupBy('key')->pluck('laatste', 'key');

        return AppSetting::query()->pluck('value', 'key')
            ->map(fn (string $waarde, string $key) => ['waarde' => $waarde, 'versie' => isset($versies[$key]) ? (int) $versies[$key] : null])
            ->all();
    }
}
