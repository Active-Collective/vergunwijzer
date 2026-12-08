<?php

namespace App\Services;

use App\Contracts\AanvraagKoppeling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Standaard zonder koppeling: een notificatie wordt niet verwerkt. */
class GeenAanvraagKoppeling implements AanvraagKoppeling
{
    public function verwerkNotificatie(Request $request): JsonResponse
    {
        return response()->json(['error' => 'Er is geen aanvraagkoppeling geconfigureerd.'], 501);
    }
}
