<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/isworking', function () {
    return response()->json(200);
});

Route::middleware(['auth'])->group(function () {
    Route::post('/document/html_to_doc', [DocumentController::class, 'convertHtmlToDocx'])->name('document.convertHtmlToDocx');
    Route::get('/document/download/{id}', [DocumentController::class, 'generateIndicationDocumentByDocumentId'])->name('document.generateIndicationDocumentByDocumentId');
});
