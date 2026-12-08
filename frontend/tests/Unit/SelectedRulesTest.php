<?php

namespace Tests\Unit;

use App\Models\Application;
use App\Models\ApplicationAdvice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SelectedRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_and_legacy_double_encoded_selections_read_the_same(): void
    {
        Event::fake();
        $rules = ['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3']];

        $nieuw = Application::create(['description' => 'nieuw']);
        ApplicationAdvice::create(['application_id' => $nieuw->id, 'selected_rules' => $rules]);

        // Zo sloegen oudere versies het op: json_encode() bovenop de array-cast.
        $oud = Application::create(['description' => 'oud']);
        ApplicationAdvice::create(['application_id' => $oud->id, 'selected_rules' => json_encode($rules)]);

        foreach ([$nieuw, $oud] as $application) {
            $this->assertSame(['w'], $application->selected_rules->bestemmingsvlakken);
            $this->assertSame(['w|12.2.3'], $application->selected_rules->artikelen);
        }
    }
}
