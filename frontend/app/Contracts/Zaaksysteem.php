<?php

namespace App\Contracts;

/**
 * Koppeling met het zaaksysteem van de gemeente. De publieke versie levert alleen deze interface en een
 * lege implementatie (GeenZaaksysteem); de echte koppeling staat niet in de open-source code.
 */
interface Zaaksysteem
{
    /** Importeert de indicatieverzoeken uit het zaaksysteem. */
    public function importIndicationRequests(): array;

    /** Importeert de recente vergunningsaanvragen uit het zaaksysteem. */
    public function importPermitApplications(): array;

    /** Werkt de lokale aanvraag met dit DSO-nummer bij vanuit het zaaksysteem; false als dat niet kan. */
    public function updateApplicationByDsoNumber(int|string|null $dsoNumber): bool;

    /**
     * De gegevens voor de indicatieverzoek-brief (advies, aanvrager, adres, behandelaar, ...) van een lokale aanvraag.
     * Een string is een foutmelding.
     *
     * @return array<string, mixed>|string
     */
    public function briefGegevens(int|string $applicationId, string $extraInformation = ''): array|string;
}
