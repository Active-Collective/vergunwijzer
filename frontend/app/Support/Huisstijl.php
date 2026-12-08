<?php

namespace App\Support;

use App\Exceptions\InstellingOngeldig;
use App\Models\AppSetting;
use Throwable;

/** Naam, kleuren en logo van het paneel: instelling `huisstijl`, met config/branding.php (.env) als terugval. */
final class Huisstijl
{
    public const SLEUTEL = 'huisstijl';

    private const MAX_BYTES = 262144;

    /** @return array{naam: string, kleur_primair: string, kleur_secundair: string, logo: string, favicon: string} */
    public static function waarden(): array
    {
        $standaard = [
            'naam' => config('branding.name'),
            'kleur_primair' => config('branding.primary_color'),
            'kleur_secundair' => config('branding.secondary_color'),
            'logo' => config('branding.logo'),
            'favicon' => config('branding.favicon'),
        ];

        try {
            $ingesteld = json_decode(AppSetting::lookup(self::SLEUTEL), true);
        } catch (Throwable) {
            return $standaard; // niet ingesteld, of de database is er (nog) niet, bijvoorbeeld tijdens het migreren
        }

        foreach ($standaard as $veld => $waarde) {
            $gekozen = is_array($ingesteld) ? ($ingesteld[$veld] ?? null) : null;
            if (is_string($gekozen) && trim($gekozen) !== '') {
                $standaard[$veld] = trim($gekozen);
            }
        }

        return $standaard;
    }

    /** Pad onder public/ of volledige URL ongewijzigd, een ingebouwde afbeelding (data-URI) ook. */
    public static function url(string $waarde): string
    {
        return str_starts_with($waarde, 'data:') ? $waarde : asset($waarde);
    }

    /**
     * Zet een geüpload logo of favicon om naar een data-URI; png, jpg, webp of een veilige svg, maximaal 256 KB.
     *
     * @throws InstellingOngeldig
     */
    public static function afbeelding(string $inhoud, string $mime, string $extensie): string
    {
        if (strlen($inhoud) > self::MAX_BYTES) {
            throw new InstellingOngeldig('De afbeelding is te groot (maximaal 256 KB).');
        }
        if (strtolower($extensie) === 'svg') {
            if (! preg_match('/<svg[\s>]/i', $inhoud) || preg_match('/<script|<foreignObject|\son\w+\s*=|javascript:/i', $inhoud)) {
                throw new InstellingOngeldig('Dit is geen veilige svg (geen scripts of gebeurtenissen toegestaan).');
            }
            $mime = 'image/svg+xml';
        } elseif (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new InstellingOngeldig('Kies een png-, jpg-, webp- of svg-bestand.');
        }

        return 'data:'.$mime.';base64,'.base64_encode($inhoud);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InstellingOngeldig
     */
    public static function controleer(array $data): void
    {
        foreach (['kleur_primair', 'kleur_secundair'] as $veld) {
            $kleur = trim((string) ($data[$veld] ?? ''));
            if ($kleur !== '' && ! preg_match('/^#[0-9a-fA-F]{6}$/', $kleur)) {
                throw new InstellingOngeldig("'{$veld}' moet een kleurcode zijn zoals #2563eb.");
            }
        }
        foreach (['logo', 'favicon'] as $veld) {
            $bron = trim((string) ($data[$veld] ?? ''));
            if ($bron !== '' && ! preg_match('#^(/[^\s]*|https?://[^\s]+|data:image/(png|jpeg|webp|svg\+xml);base64,[A-Za-z0-9+/=]+)$#', $bron)) {
                throw new InstellingOngeldig("'{$veld}' moet een pad (/images/logo.svg), een URL of een geüpload bestand zijn.");
            }
            if (strlen($bron) > self::MAX_BYTES * 4 / 3 + 100) {
                throw new InstellingOngeldig("'{$veld}' is te groot.");
            }
        }
        $primair = strtolower(trim((string) ($data['kleur_primair'] ?? '')));
        if ($primair !== '' && $primair === strtolower(trim((string) ($data['kleur_secundair'] ?? '')))) {
            throw new InstellingOngeldig('Primaire en secundaire kleur moeten verschillen: de categorielabels gebruiken ze om zich te onderscheiden.');
        }
    }
}
