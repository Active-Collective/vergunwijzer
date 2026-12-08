<?php

namespace App\Services\Documents;

use App\Contracts\Zaaksysteem;
use App\Models\ResultDocument;
use App\Services\QuickScanClient;
use App\Services\QuickScanInstellingen;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentService
{
    public function __construct(private Zaaksysteem $zaaksysteem)
    {
    }

    /**
     * Genereer het indicatieverzoek-document.
     *
     * @return string|null Het pad op de public disk, of null als het mislukt is.
     */
    public function generateDocument($requestId, $extraInformation = ''): ?string
    {
        $requestUrl = QuickScanClient::baseUrl().'document/generate-vooroverleg-document';
        $documentFolder = 'documents';

        try {
            $requestBody = $this->getRequestBodyForDocument($requestId, $extraInformation);
            if (! is_array($requestBody)) {
                Log::error("Geen documentgegevens voor application {$requestId}: {$requestBody}");

                return null;
            }

            $response = QuickScanClient::http(120, ['Content-Type' => 'application/json'])
                ->post($requestUrl, $requestBody + ['instellingen' => QuickScanInstellingen::envelop()]);
            if (! $response->successful()) {
                Log::error("Document genereren mislukt voor application {$requestId}: HTTP {$response->status()}");

                return null;
            }

            $filepath = $documentFolder.'/'.$requestId.'_'.Str::uuid().'.docx';
            Storage::disk(ResultDocument::DISK)->put($filepath, $response->body());
            $this->addResultDocument($filepath, $requestBody, $requestId);

            return $filepath;
        } catch (\Exception $e) {
            Log::error("Document genereren mislukt voor application {$requestId}: ".$e->getMessage());

            return null;
        }
    }

    public function getRequestBodyForDocument($id = 18278, $extraInformation = ''): array|string
    {
        return $this->zaaksysteem->briefGegevens($id, (string) $extraInformation);
    }

    private function addResultDocument($fileName, $input, $requestId)
    {
        $resultDocument = new ResultDocument;
        $resultDocument->document_path = (string) $fileName;
        $resultDocument->input = json_encode($input);
        $resultDocument->application_id = $requestId;
        $resultDocument->save();
    }

    // TODO: Knop om de orginele documenten te downloaden
}
