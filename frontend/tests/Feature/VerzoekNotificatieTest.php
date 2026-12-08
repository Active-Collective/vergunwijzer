<?php

namespace Tests\Feature;

use App\Contracts\AanvraagKoppeling;
use App\Services\GeenAanvraagKoppeling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class VerzoekNotificatieTest extends TestCase
{
    private function melding(): array
    {
        return ['xml' => UploadedFile::fake()->createWithContent('verzoek.xml', '<root/>')];
    }

    public function test_a_notification_needs_the_webhook_key(): void
    {
        $this->postJson('/api/verzoeknotificaties', $this->melding())->assertForbidden();
        $this->postJson('/api/verzoeknotificaties', $this->melding(), ['x-api-key' => 'fout'])->assertForbidden();
    }

    public function test_without_a_connection_the_notification_is_not_processed(): void
    {
        $this->app->bind(AanvraagKoppeling::class, GeenAanvraagKoppeling::class);

        $this->postJson('/api/verzoeknotificaties', $this->melding(), ['x-api-key' => 'test-key'])
            ->assertStatus(501)
            ->assertJson(['error' => 'Er is geen aanvraagkoppeling geconfigureerd.']);
    }

    public function test_the_notification_is_handed_to_the_connection(): void
    {
        $koppeling = \Mockery::mock(AanvraagKoppeling::class);
        $koppeling->shouldReceive('verwerkNotificatie')->once()
            ->withArgs(fn (Request $request) => $request->hasFile('xml'))
            ->andReturn(new JsonResponse(['message' => 'ontvangen']));
        $this->app->instance(AanvraagKoppeling::class, $koppeling);

        $this->postJson('/api/verzoeknotificaties', $this->melding(), ['x-api-key' => 'test-key'])
            ->assertOk()
            ->assertJson(['message' => 'ontvangen']);
    }
}
