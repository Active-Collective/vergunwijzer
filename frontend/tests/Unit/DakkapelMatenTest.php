<?php

namespace Tests\Unit;

use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class DakkapelMatenTest extends TestCase
{
    use RefreshDatabase;

    public function test_dakkapel_measurements_are_sent_to_quickscan_and_described_for_the_model(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('rule_data/5.json', json_encode([
            'result_status' => 'complete',
            'bestemmings_vlakken_results' => [
                ['id' => 'w', 'naam' => 'Wonen (enkelbestemming)', 'teksten' => [['12.2.3 Toevoegingen aan het hoofdgebouw' => 'c.een dakkapel …']]],
            ],
        ]));
        $application = (new Application)->forceFill(['id' => 5, 'rule_data_path' => 'rule_data/5.json']);
        $application->setRelation('lastAdvice', null);
        $review = app(ApplicationRuleDataReviewService::class);

        $api = Mockery::mock(ExternalApiService::class);
        $api->shouldReceive('generateAdvice')
            ->once()
            ->withArgs(function ($app, $details, $model, $extra, $activity, $designation, $addition, $cancelKey, $main, $maten) {
                return $maten === ['gevel' => 'voor', 'hoogte' => '1.5']
                    && str_contains($details, 'gevel voorgevel of naar openbaar gebied gerichte zijgevel, hoogte vanaf voet dakkapel 1.5 m');
            })
            ->andReturn('');

        (new ProcessAdvice($application, [
            'activity' => 'dakkapel',
            'dakkapel_maten' => ['gevel' => 'voor', 'breedte' => '', 'hoogte' => '1.5'],
            'rules' => ['bestemmingsvlakken' => ['w']],
        ]))->handle($api, $review);
    }
}
