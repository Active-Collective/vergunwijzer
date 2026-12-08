<?php

namespace App\Jobs;

use App\Models\Application;
use App\Support\ArtikelVoorstel;
use App\Support\RegelData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** AI-voorselectie van artikelen zodra de regels van een aanvraag binnen zijn. */
class VoorselecteerArtikelen implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // ponytail: één poging; lukt het niet, dan vraagt het formulier het voorstel alsnog op bij openen.
    public int $tries = 1;

    public function __construct(public int $applicationId)
    {
    }

    public function handle(): void
    {
        $application = Application::find($this->applicationId);
        if (! $application || ! ArtikelVoorstel::regelsBinnen($application)) {
            return;
        }

        $vlakIds = RegelData::defaultBestemmingsvlakIds(RegelData::artikelVlakken($application));
        if (ArtikelVoorstel::onvolledig($application, $vlakIds)) {
            ArtikelVoorstel::maak($application, $vlakIds);
        }
    }
}
