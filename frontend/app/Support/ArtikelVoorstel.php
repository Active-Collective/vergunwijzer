<?php

namespace App\Support;

use App\Models\Application;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use App\Services\QuickScanConfigClient;

/**
 * AI-voorselectie van de te toetsen artikelen op basis van alleen de aanvraag (omschrijving,
 * toelichting en de antwoorden uit het DSO-aanvraagformulier), zodat die al klaarstaat als de
 * behandelaar het dossier opent.
 */
final class ArtikelVoorstel
{
    /**
     * Vraagt een voorstel voor de artikelen van de gegeven (of standaard) bestemmingsvlakken
     * en slaat het op bij de aanvraag. [sleutel => ['voorstel' => bool, 'reden' => string]] of null.
     */
    public static function maak(Application $application, ?array $vlakIds = null): ?array
    {
        $vlakken = RegelData::artikelVlakken($application);
        $vlakIds ??= RegelData::defaultBestemmingsvlakIds($vlakken);
        $artikelen = ArtikelSelectie::voorVoorstel($vlakken, $vlakIds);
        if ($artikelen === []) {
            return null;
        }

        $details = json_decode((string) $application->application_details);
        $voorstel = app(ExternalApiService::class)->proposeArticles(
            $artikelen,
            trim(DsoAanvraag::toelichting($application)."\n".DsoAanvraag::voor($application)),
            (string) ($details->vx_project->vx_omschrijving ?? $application->description ?? ''),
            '',
            app(QuickScanConfigClient::class)->standaardModel(),
        );
        if ($voorstel === null) {
            return null;
        }

        // Aanvullen: eerdere voorstellen voor andere bestemmingen blijven bruikbaar.
        $application->forceFill(['artikel_voorstel' => array_merge((array) $application->artikel_voorstel, $voorstel)])->saveQuietly();

        return $application->artikel_voorstel;
    }

    /** Ontbreekt er voor een van de artikelen van deze vlakken nog een voorstel? */
    /** Pas als alle regels binnen zijn (volledige, bruikbare regeldata) heeft een voorstel zin. */
    public static function regelsBinnen(Application $application): bool
    {
        return ! app(ApplicationRuleDataReviewService::class)->resolve($application)->requiresManualCheck;
    }

    public static function onvolledig(Application $application, array $vlakIds): bool
    {
        $sleutels = array_column(ArtikelSelectie::voorVoorstel(RegelData::artikelVlakken($application), $vlakIds), 'sleutel');

        return array_diff($sleutels, array_keys((array) $application->artikel_voorstel)) !== [];
    }
}
