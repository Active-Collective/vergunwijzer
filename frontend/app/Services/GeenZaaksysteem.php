<?php

namespace App\Services;

use App\Contracts\Zaaksysteem;

/** Standaard zonder koppeling: er wordt niets geïmporteerd of bijgewerkt en er zijn geen briefgegevens. */
class GeenZaaksysteem implements Zaaksysteem
{
    public function importIndicationRequests(): array
    {
        return [];
    }

    public function importPermitApplications(): array
    {
        return [];
    }

    public function updateApplicationByDsoNumber(int|string|null $dsoNumber): bool
    {
        return false;
    }

    public function briefGegevens(int|string $applicationId, string $extraInformation = ''): array|string
    {
        return 'Er is geen zaaksysteem gekoppeld.';
    }
}
