<?php

namespace Tests\Feature;

use App\Events\ApplicationCreated;
use App\Models\Application;
use App\Models\ResultDocument;
use App\Models\User;
use App\Services\DocumentConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PrivateDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Alleen de aanmaak-event: een volledige fake blokkeert ook de cache-reset van spatie/permission.
        Event::fake([ApplicationCreated::class]);
        Storage::fake('public');
        Storage::fake(ResultDocument::DISK);
    }

    public function test_existing_public_documents_are_moved_to_the_private_disk(): void
    {
        Storage::disk('public')->put('documents/brief.docx', 'inhoud');
        Storage::disk('public')->put('avatars/foto.png', 'blijft');

        $this->artisan('documents:move-to-private')->assertSuccessful();
        $this->artisan('documents:move-to-private')->assertSuccessful();

        Storage::disk('public')->assertMissing('documents/brief.docx');
        Storage::disk('public')->assertExists('avatars/foto.png');
        $this->assertSame('inhoud', Storage::disk(ResultDocument::DISK)->get('documents/brief.docx'));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        Storage::disk('public')->put('documents/brief.docx', 'inhoud');

        $this->artisan('documents:move-to-private', ['--dry-run' => true])->assertSuccessful();

        Storage::disk('public')->assertExists('documents/brief.docx');
        Storage::disk(ResultDocument::DISK)->assertMissing('documents/brief.docx');
    }

    public function test_a_document_is_only_downloadable_with_permission(): void
    {
        $document = $this->document();

        $this->actingAs(User::factory()->create())
            ->get(route('document.generateIndicationDocumentByDocumentId', $document->id))
            ->assertForbidden();

        $this->actingAs($this->userWith('view_application'))
            ->get(route('document.generateIndicationDocumentByDocumentId', $document->id))
            ->assertOk();
    }

    public function test_converting_html_requires_update_permission_and_ignores_the_filename_for_storage(): void
    {
        $this->fakeQuickScan();
        $document = $this->document();
        $body = ['html' => '<p>x</p>', 'id' => $document->application_id, 'filename' => '../../.env'];

        $this->actingAs(User::factory()->create())->postJson('/document/html_to_doc', $body)->assertForbidden();

        $this->actingAs($this->userWith('update_application'))->postJson('/document/html_to_doc', $body)
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="_env.docx"');
        $files = Storage::disk(ResultDocument::DISK)->allFiles('documents');
        $this->assertCount(2, $files);
        $this->assertMatchesRegularExpression("~^documents/{$document->application_id}_[0-9a-f-]{36}\\.docx$~", $document->application->latestResultDocument->document_path);
    }

    public function test_editing_a_letter_keeps_the_generated_version(): void
    {
        $this->fakeQuickScan();
        $original = $this->document();

        $first = DocumentConversionService::convertHtmlToDocx('<p>eerste bewerking</p>', $original->application_id);
        $second = DocumentConversionService::convertHtmlToDocx('<p>tweede bewerking</p>', $original->application_id);

        $disk = Storage::disk(ResultDocument::DISK);
        // De gegenereerde brief blijft ongewijzigd naast één bewerkte versie.
        $this->assertSame('inhoud', $disk->get($original->fresh()->document_path));
        $this->assertSame('documents/brief.docx', $original->fresh()->document_path);
        $versies = ResultDocument::where('application_id', $original->application_id)->orderBy('id')->get();
        $this->assertSame([false, true], $versies->pluck('is_edited')->map(fn ($v) => (bool) $v)->all());
        $this->assertSame($second['filepath'], $versies->last()->document_path);
        // Het vervangen bewerkte bestand is opgeruimd; geen losse bestanden.
        $disk->assertMissing($first['filepath']);
        $this->assertCount(2, $disk->allFiles('documents'));
    }

    private function fakeQuickScan(): void
    {
        config(['services.quickscan.url' => 'https://quickscan.example.test/api/']);
        Http::fake(['*' => Http::response('docx')]);
    }

    private function document(): ResultDocument
    {
        $application = Application::create(['description' => 'test', 'status' => 'open', 'application_category_id' => 1]);
        Storage::disk(ResultDocument::DISK)->put('documents/brief.docx', 'inhoud');

        return ResultDocument::create(['document_path' => 'documents/brief.docx', 'application_id' => $application->id, 'input' => '{}']);
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }
}
