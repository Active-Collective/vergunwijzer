<?php

namespace Tests\Feature;

use App\Events\ApplicationCreated;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Models\Application;
use App\Models\ApplicationAdvice;
use App\Models\ApplicationCategory;
use App\Models\ResultDocument;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

class IndicationRequestSaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_an_indication_request_stores_the_letter_without_advice_fields(): void
    {
        Event::fake([ApplicationCreated::class]);
        Storage::fake(ResultDocument::DISK);
        Gate::before(fn () => true);
        config(['services.quickscan.url' => 'https://quickscan.example.test/api/']);
        Http::fake(['*' => Http::response('docx')]);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        ApplicationCategory::create(['name' => 'Vergunningsaanvraag']);
        $categorie = ApplicationCategory::create(['name' => 'Indicatieverzoek']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'application_category_id' => $categorie->id]);
        // Een echte docx: de editor laadt de brief met PhpWord.
        $brief = new PhpWord;
        $brief->addSection()->addText('gegenereerde brief');
        Storage::disk(ResultDocument::DISK)->makeDirectory('documents');
        IOFactory::createWriter($brief, 'Word2007')->save(Storage::disk(ResultDocument::DISK)->path('documents/brief.docx'));
        ResultDocument::create(['document_path' => 'documents/brief.docx', 'application_id' => $application->id, 'input' => '{}']);

        Livewire::test(EditApplication::class, ['record' => $application->id])
            ->set('data.latestResultDocument', '<p>bewerkte brief</p>')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, ApplicationAdvice::count());
        $this->assertSame(2, ResultDocument::where('application_id', $application->id)->count());
        Storage::disk(ResultDocument::DISK)->assertExists('documents/brief.docx');
    }
}
