<?php

namespace Tests\Unit;

use App\Contracts\Zaaksysteem;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Services\Documents\DocumentService;
use App\Services\GeenZaaksysteem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ZaaksysteemTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_empty_default_does_nothing(): void
    {
        $zaaksysteem = new GeenZaaksysteem;

        $this->assertSame([], $zaaksysteem->importIndicationRequests());
        $this->assertSame([], $zaaksysteem->importPermitApplications());
        $this->assertFalse($zaaksysteem->updateApplicationByDsoNumber('2026001'));
        $this->assertIsString($zaaksysteem->briefGegevens(1));
    }

    public function test_the_container_always_resolves_a_case_system(): void
    {
        $this->assertInstanceOf(Zaaksysteem::class, app(Zaaksysteem::class));
    }

    public function test_the_letter_data_comes_from_the_case_system(): void
    {
        $zaaksysteem = \Mockery::mock(Zaaksysteem::class);
        $zaaksysteem->shouldReceive('briefGegevens')->once()->with(7, 'extra')->andReturn(['advice' => 'ok']);

        $this->assertSame(['advice' => 'ok'], (new DocumentService($zaaksysteem))->getRequestBodyForDocument(7, 'extra'));
    }

    public function test_without_a_case_system_no_letter_is_generated(): void
    {
        Storage::fake('local');
        Http::fake();
        config(['services.quickscan.url' => 'https://quickscan.example.test/api/']);
        ApplicationCategory::create(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'application_category_id' => 1]);

        $this->assertNull((new DocumentService(new GeenZaaksysteem))->generateDocument($application->id));
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));
        Http::assertNothingSent();
    }
}
