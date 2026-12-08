<?php

namespace Tests\Unit;

use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Services\ApplicationRuleDataReviewService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class EditApplicationReviewGuardTest extends TestCase
{
    public function test_generate_advice_action_is_hidden_for_partial_rule_data(): void
    {
        $page = $this->pageWithPartialRuleData();
        $method = new ReflectionMethod($page, 'getFormActions');
        $actions = $method->invoke($page);
        $generateAdvice = collect($actions)
            ->first(fn ($action): bool => $action->getName() === 'generateAdvice');

        $this->assertNotNull($generateAdvice);
        $this->assertTrue($generateAdvice->isHidden());
    }

    public function test_direct_generate_advice_call_does_not_dispatch_a_job(): void
    {
        Bus::fake();
        $page = $this->pageWithPartialRuleData();

        $page->generateAdvice();

        Bus::assertNotDispatched(ProcessAdvice::class);
    }

    private function pageWithPartialRuleData(): EditApplication
    {
        Storage::fake('local');
        Storage::disk('local')->put('rule_data/123.json', json_encode([
            'requires_manual_check' => true,
            'manual_check_reasons' => [
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
            ],
        ]));

        $page = app(EditApplication::class);
        $application = (new Application)->forceFill([
            'id' => 123,
            'rule_data_path' => 'rule_data/123.json',
            'is_generating_advice' => false,
        ]);
        $application->setRelation('category', null);
        $application->setRelation('lastAdvice', null);
        $page->record = $application;

        return $page;
    }
}
