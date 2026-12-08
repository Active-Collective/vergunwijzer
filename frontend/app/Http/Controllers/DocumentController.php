<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\ResultDocument;
use App\Services\DocumentConversionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller
{
    public function convertHtmlToDocx(Request $request)
    {
        $htmlContent = $request->input('html');
        $id = $request->input('id');
        // Alleen voor de downloadnaam; geen aanhalingstekens of mappen in de header.
        $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', basename((string) $request->input('filename', 'document')));

        if ($id !== null) {
            $this->authorize('update', Application::findOrFail($id));
        }

        try {
            $result = DocumentConversionService::convertHtmlToDocx($htmlContent, $id);
            $docxContent = $result['docxContent'];

            return response($docxContent)
                ->header('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
                ->header('Content-Disposition', 'attachment; filename="'.$filename.'.docx"');
        } catch (\Exception $e) {
            Log::error('Omzetten van HTML naar DOCX mislukt: '.$e->getMessage());

            return response()->json(['error' => 'Error in converting HTML to DOCX.'], 500);
        }
    }

    public function generateIndicationDocumentByDocumentId($id, $extraInformation = '')
    {
        if (! is_numeric($id)) {
            return response()->json(['error' => 'Invalid ID.'], 400);
        }

        $document = ResultDocument::with('application')->findOrFail($id);
        $this->authorize('view', $document->application);

        try {
            $filePath = Storage::disk(ResultDocument::DISK)->path($document->document_path);

            if ($document->document_path && file_exists($filePath)) {
                return response()->download($filePath);
            } else {
                return response()->json(['error' => 'Document could not be generated or found.'], 404);
            }
        } catch (\Exception $e) {
            Log::error("Document {$id} downloaden mislukt: ".$e->getMessage());

            return response()->json(['error' => 'Error in generating document.'], 500);
        }
    }
}
