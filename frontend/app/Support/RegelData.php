<?php

namespace App\Support;

use App\Models\Application;
use Illuminate\Support\Facades\Storage;

/**
 * Regeldata (rule_data/{id}.json) van een aanvraag, zoals Quick Scan die levert.
 */
final class RegelData
{
    /** Laatst gedecodeerde regeldata: [hash van de inhoud, data]. Het formulier leest hetzelfde bestand meerdere keren. */
    private static ?array $cache = null;

    public static function voor(Application $record): array
    {
        $disk = Storage::disk('local');
        if (! $record->rule_data_path || ! $disk->exists($record->rule_data_path)) {
            return [];
        }

        // Op inhoud sleutelen: na het opnieuw ophalen staat er nieuwe data onder hetzelfde pad.
        $inhoud = (string) $disk->get($record->rule_data_path);
        $hash = hash('xxh128', $inhoud);
        if (self::$cache === null || self::$cache[0] !== $hash) {
            self::$cache = [$hash, json_decode($inhoud, true) ?? []];
        }

        return self::$cache[1];
    }

    public static function artikelVlakken(Application $record): array
    {
        return self::voor($record)['bestemmings_vlakken_results'] ?? [];
    }

    /**
     * Standaard aangevinkte bestemmingsvlakken: de hoofdbestemming plus dubbelbestemmingen die het
     * projectgebied grotendeels bedekken. Archeologie ligt vrijwel overal en blijft uit; de behandelaar vinkt die zelf aan.
     */
    public static function defaultBestemmingsvlakIds(array $vlakken): array
    {
        $dubbel = array_column(array_filter($vlakken, fn ($v) => ($v['type'] ?? null) === 'dubbelbestemming'
            && ($v['overlap_share'] ?? 0) >= 0.5
            && ! str_starts_with($v['naam'] ?? '', 'Waarde - Archeologie')), 'id');

        return array_values(array_unique([...self::hoofdbestemmingIds($vlakken), ...$dubbel]));
    }

    /**
     * Quick-scan levert elk vlak dat de (gebufferde) projectlocatie raakt, dus ook buren zoals een weg
     * of waterkering. Wonen houdt voorrang; anders het enkelbestemmingsvlak met de grootste overlap.
     */
    private static function hoofdbestemmingIds(array $vlakken): array
    {
        $enkel = array_values(array_filter($vlakken, fn ($v) => ($v['type'] ?? null) !== 'dubbelbestemming'));
        $candidates = $enkel ?: $vlakken;

        $wonen = array_filter($candidates, fn ($v) => str_starts_with($v['naam'] ?? '', 'Wonen'));
        if ($wonen) {
            return array_column($wonen, 'id');
        }

        $withShare = array_values(array_filter($candidates, fn ($v) => is_numeric($v['overlap_share'] ?? null)));
        if ($withShare) {
            usort($withShare, fn ($a, $b) => $b['overlap_share'] <=> $a['overlap_share']);

            return [$withShare[0]['id']];
        }

        // Oudere regeldata zonder overlap_share: alle enkelbestemmingen, de behandelaar kiest.
        return array_column($candidates, 'id');
    }
}
