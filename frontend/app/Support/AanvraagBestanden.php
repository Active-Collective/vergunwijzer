<?php

namespace App\Support;

/** Waar de opgeslagen aanvraagbestanden staan: een map onder storage/app, instelbaar met services.aanvragen.map. */
final class AanvraagBestanden
{
    public static function map(): string
    {
        return trim((string) config('services.aanvragen.map', 'aanvragen'), '/');
    }

    /** Pad (op de lokale disk) van het opgeslagen DSO-verzoek van een aanvraag. */
    public static function pad(int|string $id): string
    {
        return self::map()."/application_details_{$id}.xml";
    }
}
