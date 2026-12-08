<?php

namespace Tests\Unit;

use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Services\ExternalApiService;
use App\Support\RegelData;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class AdviceRuleSelectionTest extends TestCase
{
    public function test_wonen_is_preselected_when_present(): void
    {
        $ids = RegelData::defaultBestemmingsvlakIds([
            ['id' => 'verkeer', 'naam' => 'Verkeer (enkelbestemming)', 'type' => 'enkelbestemming', 'overlap_share' => 0.6],
            ['id' => 'wonen', 'naam' => 'Wonen (enkelbestemming)', 'type' => 'enkelbestemming', 'overlap_share' => 0.4],
        ]);

        $this->assertSame(['wonen'], $ids);
    }

    public function test_largest_overlapping_enkelbestemming_is_preselected_with_dubbelbestemmingen_that_cover_the_site(): void
    {
        $ids = RegelData::defaultBestemmingsvlakIds([
            ['id' => 'verkeer', 'naam' => 'Verkeer (enkelbestemming)', 'type' => 'enkelbestemming', 'overlap_share' => 0.05],
            ['id' => 'archeologie', 'naam' => 'Waarde - Archeologie 2 (dubbelbestemming)', 'type' => 'dubbelbestemming', 'overlap_share' => 1.0],
            ['id' => 'waterkering', 'naam' => 'Waterstaat - Waterkering (dubbelbestemming)', 'type' => 'dubbelbestemming', 'overlap_share' => 0.24],
            ['id' => 'leiding', 'naam' => 'Leiding - Water (dubbelbestemming)', 'type' => 'dubbelbestemming', 'overlap_share' => 0.9],
            ['id' => 'bedrijf', 'naam' => 'Bedrijf (enkelbestemming)', 'type' => 'enkelbestemming', 'overlap_share' => 0.95],
        ]);

        // Archeologie blijft uit, en Waterkering raakt maar een kwart van het gebied.
        $this->assertSame(['bedrijf', 'leiding'], $ids);
    }

    public function test_rule_data_without_overlap_preselects_all_enkelbestemmingen(): void
    {
        $ids = RegelData::defaultBestemmingsvlakIds([
            ['id' => 'verkeer', 'naam' => 'Verkeer (enkelbestemming)', 'type' => 'enkelbestemming'],
            ['id' => 'archeologie', 'naam' => 'Waarde - Archeologie 2 (dubbelbestemming)', 'type' => 'dubbelbestemming'],
            ['id' => 'bedrijf', 'naam' => 'Bedrijf (enkelbestemming)', 'type' => 'enkelbestemming'],
        ]);

        $this->assertSame(['verkeer', 'bedrijf'], $ids);
    }

    public function test_selected_bestemmingsvlak_is_used_instead_of_the_wonen_fallback(): void
    {
        $ruleData = ['bestemmings_vlakken_results' => [
            ['id' => 'verkeer', 'teksten' => [['7.2 Bouwregels' => 'Verkeer max 6 m']]],
            ['id' => 'bedrijf', 'teksten' => [['5.2 Bouwregels' => 'Bedrijf max 10 m']]],
        ]];
        $job = new ProcessAdvice((new Application)->forceFill(['id' => 1]), []);

        $selected = $job->extractRuleTextsFiltered($ruleData, ['bestemmingsvlakken' => ['bedrijf']]);
        $all = $job->extractRuleTextsFiltered($ruleData, [], true);

        $this->assertSame(['bedrijf'], array_keys($selected['bestemmingsvlakken']));
        $this->assertSame(['verkeer', 'bedrijf'], array_keys($all['bestemmingsvlakken']));
    }

    public function test_main_building_checkbox_tests_hoofdgebouwen_instead_of_overige_bebouwing(): void
    {
        $rules = [
            '12.2.1 Algemeen' => 'a',
            '12.2.2 Hoofdgebouwen' => 'b',
            '12.2.3 Toevoegingen aan het hoofdgebouw' => 'c',
            '12.2.5 Overige bebouwing' => 'd',
        ];

        $this->assertSame(
            ['12.2.2 Hoofdgebouwen'],
            array_keys($this->filter($rules, isMainBuilding: true)),
        );
        $this->assertSame(
            ['12.2.2 Hoofdgebouwen', '12.2.5 Overige bebouwing'],
            array_keys($this->filter($rules, isMainBuilding: false)),
        );
        $this->assertSame(
            ['5.2 Overige bebouwing'],
            array_keys($this->filter(['5.2 Overige bebouwing' => 'x'], isMainBuilding: true)),
        );
    }

    public function test_dakkapel_keeps_only_articles_with_testable_requirements(): void
    {
        $rules = [
            '12.1 Bestemmingsomschrijving' => 'a',
            '12.2.1 Algemeen' => 'b',
            '12.2.2 Hoofdgebouwen' => 'c',
            '12.2.3 Toevoegingen aan het hoofdgebouw' => 'd',
            '12.2.5 Overige bebouwing' => 'e',
        ];

        $method = new ReflectionMethod(ExternalApiService::class, 'filterRelevantRules');
        $service = (new ReflectionClass(ExternalApiService::class))->newInstanceWithoutConstructor();

        $this->assertSame(
            ['12.2.3 Toevoegingen aan het hoofdgebouw'],
            array_keys($method->invoke($service, $rules, true, false, 'dakkapel')),
        );
    }

    private function filter(array $rules, bool $isMainBuilding): array
    {
        $method = new ReflectionMethod(ExternalApiService::class, 'filterRelevantRules');

        // Zonder constructor: die bouwt een HTTP-client op API_URL, die in tests ontbreekt.
        $service = (new ReflectionClass(ExternalApiService::class))->newInstanceWithoutConstructor();

        return $method->invoke($service, $rules, false, $isMainBuilding);
    }
}
