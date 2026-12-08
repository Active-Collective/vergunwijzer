<?php

use App\Http\Controllers\VerzoekNotificatieController;
use App\Http\Middleware\EnsureTokenIsValid;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/
Route::middleware(EnsureTokenIsValid::class)->group(function () {
    Route::post('/verzoeknotificaties', [VerzoekNotificatieController::class, 'store']);
});
