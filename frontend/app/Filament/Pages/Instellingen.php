<?php

namespace App\Filament\Pages;

use App\Exceptions\InstellingOngeldig;
use App\Exceptions\QuickScanConfigOnbereikbaar;
use App\Models\AppSetting;
use App\Models\AppSettingVersion;
use App\Services\QuickScanConfigClient;
use App\Support\Huisstijl;
use App\Support\InstellingRegels;
use App\Support\RegelDiff;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Beheer van prompts en instellingen met versiegeschiedenis. Alleen voor super_admin.
 * Alle waarden staan in app_settings en gaan bij elke aanvraag mee naar de quickscan; die levert alleen het schema
 * (welke sleutels, placeholders, vorm) en controleert een waarde voor het opslaan.
 */
class Instellingen extends Page
{
    use WithFileUploads;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Instellingen';

    protected static string|\UnitEnum|null $navigationGroup = 'Beheer';

    protected static ?int $navigationSort = 30;

    protected static ?string $title = 'Instellingen';

    protected static ?string $slug = 'instellingen';

    protected string $view = 'filament.pages.instellingen';

    public ?string $sleutel = null;

    public string $waarde = '';

    public string $notitie = '';

    /** Filtert de lijst op titel, sleutel en omschrijving. */
    public string $zoek = '';

    /** Invoer per veld voor JSON-sleutels met een vaste vorm (lijsten: één item per regel; getal en ja/nee als tekst resp. bool); leeg = ruwe tekst. @var array<string, string|bool> */
    public array $invoer = [];

    public string $foutmelding = '';

    /** @var array<string, TemporaryUploadedFile|null> gekozen afbeelding per veld (logo, favicon van de huisstijl) */
    public array $uploads = [];

    /** Versie waarvan het verschil met de huidige tekst getoond wordt. */
    public ?int $bekijkId = null;

    /** @var array{value: string, titel: string, omschrijving: string|null, stappen: list<string>|null, placeholder_uitleg: array<string, string>, vorm: array<string, mixed>|null, placeholders: list<string>|null, versies: list<array<string, mixed>>}|null */
    #[Locked]
    public ?array $huidig = null;

    /** De titel staat al in het menu; zonder kop houden de panelen meer ruimte. */
    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return '';
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole(config('filament-shield.super_admin.name', 'super_admin')) ?? false;
    }

    public function kies(string $sleutel): void
    {
        $this->autoriseer();
        $this->sleutel = $sleutel;
        $this->bekijkId = null;
        $this->notitie = '';
        $this->foutmelding = '';
        $this->vernieuw();
        $this->zetWaarde((string) ($this->huidig['value'] ?? ''));
    }

    /**
     * Alle sleutels per stap van de quickscan (eigen sleutels onder Algemeen): wat de quickscan verwacht, wat de frontend zelf kent en wat er al is opgeslagen.
     * `melding` verschijnt als de quickscan niet bereikbaar is (dan ontbreken zijn sleutels en kan niet gecontroleerd worden).
     *
     * @return array{groepen: array<string, list<array{key: string, titel: string, omschrijving: string|null, afwijkt: bool, ingesteld: bool}>>, melding: string|null}
     */
    #[Computed]
    public function overzicht(): array
    {
        $melding = null;
        try {
            $schema = collect((new QuickScanConfigClient)->schema())->keyBy('key');
        } catch (QuickScanConfigOnbereikbaar) {
            $schema = collect();
            $melding = 'De quickscan is nu niet bereikbaar: zijn instellingen staan niet in de lijst en opslaan is voor die instellingen even niet mogelijk.';
        }
        $bestaand = AppSetting::query()->pluck('value', 'key');
        $afwijkend = AppSetting::afwijkendeSleutels();

        $groepen = [];
        foreach ($schema->keys()->merge($bestaand->keys())->merge(InstellingRegels::sleutels())->unique()->sort() as $key) {
            $titel = $schema[$key]['titel'] ?? InstellingRegels::titel($key);
            $omschrijving = $schema[$key]['omschrijving'] ?? InstellingRegels::omschrijving($key);
            if (trim($this->zoek) !== '' && mb_stripos("{$titel} {$key} {$omschrijving}", trim($this->zoek)) === false) {
                continue;
            }
            $stappen = $schema[$key]['stappen'] ?? null;
            $groep = $stappen === null ? 'Algemeen' : ($stappen[0] ?? 'Niet in gebruik');
            $groepen[$groep][] = [
                'key' => $key,
                'titel' => $titel,
                'omschrijving' => $omschrijving,
                'afwijkt' => in_array($key, $afwijkend, true),
                'ingesteld' => $bestaand->has($key),
            ];
        }
        ksort($groepen);

        return ['groepen' => $groepen, 'melding' => $melding];
    }

    /** Laadt de gekozen instelling in één vorm, voor beide tabbladen (eenmaal per keuze/opslag, niet per toetsaanslag). */
    private function laad(): void
    {
        $this->huidig = $this->lees();
    }

    /** @return array{value: string, titel: string, omschrijving: string|null, stappen: list<string>|null, placeholder_uitleg: array<string, string>, vorm: array<string, mixed>|null, placeholders: list<string>|null, versies: list<array<string, mixed>>}|null */
    private function lees(): ?array
    {
        if ($this->sleutel === null) {
            return null;
        }
        $schema = (new QuickScanConfigClient)->schemaVan($this->sleutel);
        if ($schema === null && ! AppSetting::bestaat($this->sleutel) && ! InstellingRegels::geregistreerd($this->sleutel)) {
            return null;
        }

        return [
            'value' => (string) AppSetting::query()->whereKey($this->sleutel)->value('value'),
            'titel' => $schema['titel'] ?? InstellingRegels::titel($this->sleutel),
            'omschrijving' => $schema['omschrijving'] ?? InstellingRegels::omschrijving($this->sleutel),
            'placeholder_uitleg' => is_array($schema['placeholder_uitleg'] ?? null) ? $schema['placeholder_uitleg'] : [],
            'stappen' => $schema !== null ? array_values($schema['stappen'] ?? []) : null,
            'vorm' => $schema['vorm'] ?? InstellingRegels::vorm($this->sleutel),
            'placeholders' => $schema !== null
                ? (is_array($schema['placeholders'] ?? null) ? array_values($schema['placeholders']) : null)
                : (InstellingRegels::isJson($this->sleutel) ? null : InstellingRegels::verplicht($this->sleutel)),
            'versies' => AppSetting::versies($this->sleutel)->map(fn (AppSettingVersion $v) => [
                'id' => $v->id,
                'bron' => $v->bron,
                'door' => $v->user?->name,
                'notitie' => $v->notitie,
                'wanneer' => $v->created_at?->toIso8601String(),
                'waarde' => $v->value,
            ])->all(),
        ];
    }

    /** Live controle van de placeholders in het bewerkvak, of null als alles klopt. */
    /** @return array{aanwezig: bool, geldig_tot?: string, dagen?: int, onderwerp?: string}|null */
    #[Computed]
    public function certificaat(): ?array
    {
        return (new QuickScanConfigClient)->certificaat();
    }

    /** @return array{bereikbaar: bool, queue_bestaat?: bool, consumers?: int, berichten?: int, fout?: string}|null */
    #[Computed]
    public function mqStatus(): ?array
    {
        return (new QuickScanConfigClient)->mqStatus();
    }

    #[Computed]
    public function controle(): ?string
    {
        $verplicht = $this->huidig['placeholders'] ?? null;
        if ($this->sleutel === null || $verplicht === null) {
            return null;
        }
        $gevonden = InstellingRegels::gevonden($this->waarde);
        $melding = InstellingRegels::melding(array_values(array_diff($verplicht, $gevonden)), array_values(array_diff($gevonden, $verplicht)));

        return $melding === '' ? null : $melding;
    }

    /** @return list<string> de {placeholders} die nu in het bewerkvak staan */
    #[Computed]
    public function gevonden(): array
    {
        return InstellingRegels::gevonden($this->waarde);
    }

    /** Zet de tekst in het bewerkvak en vult de velden als de sleutel een vaste vorm heeft. */
    private function zetWaarde(string $waarde): void
    {
        $this->waarde = $waarde;
        $this->invoer = [];
        $vorm = $this->huidig['vorm'] ?? null;
        $data = $waarde === '' && ($vorm['type'] ?? null) === 'object' ? [] : json_decode($waarde, true); // nog niet ingesteld: lege velden
        if (! is_array($vorm) || ! is_array($data)) {
            return;
        }
        if (($vorm['type'] ?? null) === 'object') {
            foreach ((array) $vorm['velden'] as $veld => $soort) {
                $this->invoer[$veld] = match ($soort) {
                    'lijst' => implode("\n", array_map('strval', (array) ($data[$veld] ?? []))),
                    'ja_nee' => (bool) ($data[$veld] ?? false),
                    default => (string) ($data[$veld] ?? ''),
                };
            }
        } elseif (($vorm['type'] ?? null) === 'lijst') {
            $this->invoer['items'] = implode("\n", array_map('strval', $data));
        }
    }

    /** Bouwt de JSON opnieuw op uit de velden; onbekende velden in de bestaande JSON blijven behouden. */
    public function updatedInvoer(): void
    {
        $vorm = $this->huidig['vorm'] ?? null;
        if (! is_array($vorm) || $this->invoer === []) {
            return;
        }
        $regels = fn (string $tekst) => array_values(array_filter(array_map('trim', explode("\n", $tekst)), fn ($r) => $r !== ''));
        if ($vorm['type'] === 'lijst') {
            $nieuw = $regels($this->invoer['items'] ?? '');
        } else {
            $nieuw = json_decode($this->waarde, true) ?: [];
            foreach ((array) $vorm['velden'] as $veld => $soort) {
                $invoer = $this->invoer[$veld] ?? '';
                $nieuw[$veld] = match ($soort) {
                    'lijst' => $regels((string) $invoer),
                    'ja_nee' => (bool) $invoer,
                    // een niet-numerieke tekst blijft tekst, zodat de quickscan hem met een duidelijke melding afwijst
                    'getal' => is_numeric(trim((string) $invoer)) ? (int) trim((string) $invoer) : trim((string) $invoer),
                    default => trim((string) $invoer),
                };
            }
        }
        $this->waarde = json_encode($nieuw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Een gekozen logo of favicon wordt als afbeelding in het veld gezet; opslaan blijft een aparte stap. */
    public function updatedUploads(mixed $bestand, string $veld): void
    {
        $this->foutmelding = '';
        $this->autoriseer();
        unset($this->uploads[$veld]);
        if (! $bestand instanceof TemporaryUploadedFile || $this->sleutel !== Huisstijl::SLEUTEL || ! in_array($veld, ['logo', 'favicon'], true)) {
            return;
        }
        try {
            $this->invoer[$veld] = Huisstijl::afbeelding((string) file_get_contents($bestand->getRealPath()), (string) $bestand->getMimeType(), $bestand->getClientOriginalExtension());
            $this->updatedInvoer();
        } catch (InstellingOngeldig $e) {
            $this->foutmelding = $e->getMessage();
        }
        $bestand->delete();
    }

    /** Terug naar de standaardafbeelding. */
    public function verwijderAfbeelding(string $veld): void
    {
        $this->autoriseer();
        if ($this->sleutel === Huisstijl::SLEUTEL && in_array($veld, ['logo', 'favicon'], true)) {
            $this->invoer[$veld] = '';
            $this->updatedInvoer();
        }
    }

    public function bekijk(int $versieId): void
    {
        $this->autoriseer();
        $this->bekijkId = $this->bekijkId === $versieId ? null : $versieId;
    }

    /** @return list<array{soort: string, tekst: string}> de gekozen versie naar de huidige tekst */
    #[Computed]
    public function verschil(): array
    {
        $versie = collect($this->huidig['versies'] ?? [])->firstWhere('id', $this->bekijkId);

        return $versie === null ? [] : RegelDiff::maak($versie['waarde'], $this->huidig['value']);
    }

    /** Wijkt de opgeslagen waarde van de gekozen instelling af van de standaard (seed)? */
    #[Computed]
    public function afwijkt(): bool
    {
        return $this->sleutel !== null && in_array($this->sleutel, AppSetting::afwijkendeSleutels(), true);
    }

    #[Computed]
    public function gewijzigd(): bool
    {
        return $this->huidig !== null && $this->waarde !== $this->huidig['value'];
    }

    public function opslaan(): void
    {
        $this->voerUit(function () {
            $this->valideerExtern($this->waarde);
            AppSetting::put((string) $this->sleutel, $this->waarde, 'scherm', auth()->user(), $this->notitie ?: null);
        }, 'Opgeslagen');
    }

    public function terugzetten(int $versieId): void
    {
        $this->voerUit(function () use ($versieId) {
            $versie = AppSettingVersion::query()->where('key', $this->sleutel)->findOrFail($versieId);
            $this->valideerExtern($versie->value);
            AppSetting::restore((string) $this->sleutel, $versieId, auth()->user());
        }, 'Versie teruggezet');
    }

    public function terugNaarStandaard(): void
    {
        $this->voerUit(function () {
            $standaard = AppSetting::standaard((string) $this->sleutel)
                ?? throw new QuickScanConfigOnbereikbaar('Er is geen standaardversie (seed) voor deze instelling.');
            $this->valideerExtern($standaard->value);
            AppSetting::restore((string) $this->sleutel, $standaard->id, auth()->user());
        }, 'Teruggezet naar de standaard');
    }

    /** Sleutels van de quickscan laat de quickscan zelf controleren; eigen sleutels controleert AppSetting::put. */
    private function valideerExtern(string $waarde): void
    {
        if (! InstellingRegels::geregistreerd((string) $this->sleutel)) {
            (new QuickScanConfigClient)->valideer((string) $this->sleutel, $waarde);
        }
    }

    private function voerUit(callable $actie, string $succes): void
    {
        $this->autoriseer();
        if ($this->sleutel === null) {
            return;
        }
        $this->foutmelding = '';
        try {
            $actie();
        } catch (InstellingOngeldig $e) {
            $this->foutmelding = 'Niet opgeslagen. '.($e->ontbrekend || $e->onbekend ? InstellingRegels::melding($e->ontbrekend, $e->onbekend) : $e->getMessage());

            return;
        } catch (QuickScanConfigOnbereikbaar $e) {
            $this->foutmelding = 'Niet gelukt: '.$e->getMessage();

            return;
        }
        $this->notitie = '';
        $this->vernieuw();
        $this->zetWaarde((string) ($this->huidig['value'] ?? ''));
        Notification::make()->success()->title($succes)->send();
    }

    private function vernieuw(): void
    {
        $this->laad();
        unset($this->controle, $this->overzicht, $this->afwijkt);
    }

    private function autoriseer(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
