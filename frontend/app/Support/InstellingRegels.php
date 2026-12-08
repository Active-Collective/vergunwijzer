<?php

namespace App\Support;

use App\Exceptions\InstellingOngeldig;

/**
 * Regels van de instellingssleutels die de frontend zelf kent (placeholders, JSON-vorm, omschrijving).
 * De sleutels van de quickscan staan hier niet: die komen uit het schema van de quickscan zelf.
 */
final class InstellingRegels
{
    /** @var array<string, list<string>> sleutel => verplichte placeholders */
    private static array $placeholders = [];

    /** @var array<string, string> korte uitleg voor het beheerscherm (alleen beschrijving, geen inhoud) */
    private static array $omschrijvingen = [];

    /** @var array<string, string> leesbare naam voor het beheerscherm */
    private static array $titels = [];

    /** @var array<string, array<string, string>> sleutel => toegestane waarden (waarde => omschrijving) */
    private static array $keuzes = [];

    /** @var array<string, array<string, mixed>> sleutel => vorm van een JSON-waarde, zoals de quickscan hem meldt */
    private static array $vormen = [];

    /**
     * @param  list<string>  $placeholders
     * @param  array<string, string>  $keuzes  alleen deze waarden zijn toegestaan (waarde => omschrijving)
     * @param  array<string, mixed>|null  $vorm  {type: 'lijst'} of {type: 'object', velden: {veld: soort}} voor een JSON-waarde
     */
    public static function registreer(string $key, array $placeholders = [], ?string $omschrijving = null, ?array $vorm = null, ?string $titel = null, array $keuzes = []): void
    {
        if ($keuzes !== []) {
            self::$keuzes[$key] = $keuzes;
        }
        self::$placeholders[$key] = $placeholders;
        if ($omschrijving !== null) {
            self::$omschrijvingen[$key] = $omschrijving;
        }
        if ($vorm !== null) {
            self::$vormen[$key] = $vorm;
        }
        if ($titel !== null) {
            self::$titels[$key] = $titel;
        }
    }

    /** @return list<string> */
    public static function sleutels(): array
    {
        return array_keys(self::$placeholders);
    }

    public static function geregistreerd(string $key): bool
    {
        return array_key_exists($key, self::$placeholders);
    }

    /** @return list<string> */
    public static function verplicht(string $key): array
    {
        return self::$placeholders[$key] ?? [];
    }

    /** @return array<string, string> toegestane waarden (waarde => omschrijving), leeg als alles mag */
    public static function keuzes(string $key): array
    {
        return self::$keuzes[$key] ?? [];
    }

    public static function titel(string $key): string
    {
        return self::$titels[$key] ?? $key;
    }

    public static function omschrijving(string $key): ?string
    {
        return self::$omschrijvingen[$key] ?? null;
    }

    /** @return array<string, mixed>|null */
    public static function vorm(string $key): ?array
    {
        return self::$vormen[$key] ?? null;
    }

    public static function isJson(string $key): bool
    {
        return isset(self::$vormen[$key]);
    }

    /** @return list<string> de {naam}-placeholders in de tekst */
    public static function gevonden(string $waarde): array
    {
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $waarde, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Controle voor sleutels die de frontend zelf kent. Voor een sleutel zonder registratie (bijvoorbeeld een van de
     * quickscan) alleen "niet leeg": de quickscan controleert zijn eigen sleutels bij het opslaan.
     *
     * @throws InstellingOngeldig
     */
    public static function valideer(string $key, string $waarde): void
    {
        if (trim($waarde) === '') {
            throw new InstellingOngeldig('De waarde mag niet leeg zijn.');
        }
        if (self::keuzes($key) !== [] && ! array_key_exists(trim($waarde), self::keuzes($key))) {
            throw new InstellingOngeldig('Kies een van de toegestane waarden: '.implode(', ', array_keys(self::keuzes($key))).'.');
        }
        if (self::isJson($key)) {
            $data = json_decode($waarde, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new InstellingOngeldig('De waarde is geen geldige JSON.');
            }
            if ($key === Huisstijl::SLEUTEL) {
                Huisstijl::controleer(is_array($data) ? $data : []);
            }
            if ((self::$vormen[$key]['type'] ?? null) === 'lijst'
                && (! is_array($data) || $data === [] || array_filter($data, fn ($x) => ! is_string($x) || trim($x) === '') !== [])) {
                throw new InstellingOngeldig('Verwacht een niet-lege lijst met teksten.');
            }

            return;
        }
        if (! self::geregistreerd($key)) {
            return;
        }
        $verplicht = self::verplicht($key);
        $gevonden = self::gevonden($waarde);
        $ontbrekend = array_values(array_diff($verplicht, $gevonden));
        $onbekend = array_values(array_diff($gevonden, $verplicht));
        if ($ontbrekend !== [] || $onbekend !== []) {
            throw new InstellingOngeldig(self::melding($ontbrekend, $onbekend), $ontbrekend, $onbekend);
        }
    }

    /**
     * @param  list<string>  $ontbrekend
     * @param  list<string>  $onbekend
     */
    public static function melding(array $ontbrekend, array $onbekend): string
    {
        $delen = [];
        if ($ontbrekend !== []) {
            $delen[] = 'Ontbrekende placeholders: '.implode(', ', array_map(fn ($p) => '{'.$p.'}', $ontbrekend)).'.';
        }
        if ($onbekend !== []) {
            $delen[] = 'Onbekende placeholders: '.implode(', ', array_map(fn ($p) => '{'.$p.'}', $onbekend)).'.';
        }

        return implode(' ', $delen);
    }
}
