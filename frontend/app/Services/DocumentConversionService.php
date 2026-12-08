<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ResultDocument;
use Exception;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentConversionService
{
    /**
     * Converteer HTML naar DOCX en sla het bestand op.
     *
     * @param  int|string  $id
     *
     * @throws Exception
     */
    public static function convertHtmlToDocx(string $htmlContent, $id): array
    {
        if (empty($htmlContent) || empty($id)) {
            throw new Exception('HTML content is required');
        }

        // Verwijder <script> tags
        $htmlContent = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $htmlContent);
        $htmlContent = str_replace('<p><br></p>', '<br>', $htmlContent);
        $htmlContent = str_replace('<p> </p>', '<br>', $htmlContent);
        $response = QuickScanClient::http(60)->post(QuickScanClient::baseUrl().'document/html_to_doc', [
            'html_content' => $htmlContent,
        ]);

        if ($response->failed()) {
            throw new Exception('Error in converting HTML to DOCX');
        }

        $docxContent = $response->body();

        // Elke opgeslagen versie krijgt een eigen bestand, zodat eerdere versies (en de gegenereerde brief) blijven.
        $filepath = 'documents/'.(int) $id.'_'.Str::uuid().'.docx';
        $disk = Storage::disk(ResultDocument::DISK);
        $disk->put($filepath, $docxContent);

        $latest = Application::find($id)?->latestResultDocument;

        if ($latest?->is_edited) {
            // De bewerkte versie wordt bijgewerkt; het vorige bewerkte bestand is dan niet meer in gebruik.
            $previous = $latest->document_path;
            $latest->update(['document_path' => $filepath]);
            if ($previous && ! ResultDocument::where('document_path', $previous)->exists()) {
                $disk->delete($previous);
            }
        } elseif ($latest) {
            // Eerste bewerking: een nieuwe versie naast de gegenereerde brief.
            $edited = $latest->replicate();
            $edited->document_path = $filepath;
            $edited->is_edited = true;
            $edited->save();
        }

        return [
            'docxContent' => $docxContent,
            'filepath' => $filepath,
        ];
    }
}
