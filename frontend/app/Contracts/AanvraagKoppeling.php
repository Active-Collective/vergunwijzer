<?php

namespace App\Contracts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ontvangt de notificatie van het aanvraagplatform over een nieuwe aanvraag. De publieke versie levert alleen
 * deze interface en een lege implementatie (GeenAanvraagKoppeling); de echte koppeling staat niet in de open-source code.
 */
interface AanvraagKoppeling
{
    /** Verwerkt een binnengekomen notificatie en geeft het antwoord voor de afzender terug. */
    public function verwerkNotificatie(Request $request): JsonResponse;
}
