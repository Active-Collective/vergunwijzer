<?php

namespace App\Http\Controllers;

use App\Contracts\AanvraagKoppeling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VerzoekNotificatieController extends Controller
{
    public function store(Request $request, AanvraagKoppeling $koppeling): JsonResponse
    {
        return $koppeling->verwerkNotificatie($request);
    }
}
