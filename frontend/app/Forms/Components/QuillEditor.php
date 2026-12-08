<?php

namespace App\Forms\Components;

use App\Models\ResultDocument;
use App\Services\DocumentConversionService;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;

class QuillEditor extends Field
{
    // De Blade view die de editor rendert
    protected string $view = 'forms.components.quill-editor';

    // Eigenschap om extra file content in te stellen (bijvoorbeeld via een closure)
    protected string|Closure $fileContents = '';

    // Eigenschap voor de default-waarde
    protected Closure|string|null $defaultValue = null;

    /**
     * Stel de file content in (kan een closure zijn) om de inhoud voor de editor op te halen.
     */
    public function fileContents(string|Closure $fileContents): static
    {
        $this->fileContents = $fileContents;

        return $this;
    }

    /**
     * Haal de file contents op door de closure te evalueren.
     */
    public function getFileContents(): string
    {
        return $this->evaluate($this->fileContents);
    }

    /**
     * Stel een default waarde in.
     */
    public function default(mixed $default): static
    {
        $this->defaultValue = $default;

        return parent::default($default);
    }

    /**
     * Configureer standaardgedrag en callbacks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Na het hydrateren van de state: stel een default waarde in indien nodig.
        $this->afterStateHydrated(function (self $component, $state) {
            if ($state === null) {
                $component->state($component->getDefaultState());
            }
        });

        // Pas de state aan (bijv. converteer HTML naar DOCX) voordat het formulier de data ophaalt.
        $this->dehydrateStateUsing(function (self $component, $state) {
            if (! empty($state)) {
                // Probeer de record-id op te halen; dit werkt in edit-formulieren
                $record = $component->getRecord();
                $recordId = $record instanceof \Illuminate\Database\Eloquent\Model ? $record->getKey() : null;

                try {
                    $result = DocumentConversionService::convertHtmlToDocx($state, $recordId);

                    // Geef het nieuwe bestandspad terug zodat dit in de database wordt opgeslagen
                    return $result['filepath'];
                } catch (\Exception $e) {
                    Log::error('Omzetten van HTML naar DOCX mislukt voor application '.$recordId.': '.$e->getMessage());

                    Notification::make()
                        ->title('Document kon niet worden opgeslagen')
                        ->body('Het omzetten naar Word is mislukt. Probeer het later opnieuw.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }
            }

            return $state;
        });
    }

    /**
     * Retourneer de default state. Dit wordt gebruikt bij reset van het formulier.
     */
    public function getDefaultState(): mixed
    {
        return $this->defaultValue ?? '';
    }

    /**
     * Haal de inhoud van het bestand op dat aan het record gekoppeld is.
     *
     * Als er een document_path in het record staat, wordt dat pad gebruikt;
     * anders wordt een voorbeeldbestand gebruikt.
     */
    public function getFileContentFromRecord(): string
    {
        $record = $this->getRecord();
        if (! $record) {
            return '';
        }

        // Gebruik de huidige state path als veldnaam
        $field = $this->getStatePath();
        $field = str_replace('data.', '', $field);
        $filepath = $record->{$field}->document_path ?? null;

        // Bepaal het bestandspad op basis van de waarde uit het record
        $filepath = $filepath
            ? Storage::disk(ResultDocument::DISK)->path($filepath)
            : '';

        if (file_exists($filepath)) {
            $phpWord = IOFactory::load($filepath);
            $htmlWriter = IOFactory::createWriter($phpWord, 'HTML');
            ob_start();
            $htmlWriter->save('php://output');
            $html = ob_get_clean();

            return $html;
        }

        return 'File not found.';
    }
}
