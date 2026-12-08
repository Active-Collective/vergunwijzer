<?php

namespace Database\Seeders;

use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Models\AppSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        // De demo heeft lokale regeldata. Sla het event over dat gegevens bij het DSO ophaalt.
        $aanvraag = Application::withoutEvents(fn () => Application::firstOrCreate(
            ['case_number' => 'DEMO-0001'],
            [
                'description' => 'Demo: dakkapel aan de achterzijde',
                'status' => 'open',
                'street' => 'Voorbeeldstraat',
                'house_number' => '1',
                'city' => 'Voorbeeldstad',
                'application_category_id' => ApplicationCategory::where('name', 'Vergunningsaanvraag')->firstOrFail()->id,
            ],
        ));

        if (! $aanvraag->rule_data_path) {
            $pad = "rule_data/{$aanvraag->id}.json";
            $geschreven = Storage::disk('local')->put($pad, json_encode([
                'bestemmings_vlakken_results' => [[
                    'id' => 'demo-wonen',
                    'naam' => 'Wonen (fictief)',
                    'type' => 'enkelbestemming',
                    'teksten' => [[
                        '1.1 Dakkapel (fictief)' => 'Voor deze oefencasus is een dakkapel aan de achterzijde toegestaan tot 1,5 meter hoog.',
                    ]],
                ]],
            ], JSON_THROW_ON_ERROR));

            if (! $geschreven) {
                throw new RuntimeException('De fictieve regeldata kon niet worden opgeslagen.');
            }
            $aanvraag->update(['rule_data_path' => $pad]);
        }

        $prompts = [
            'prompt.haalbaarheid' => 'Vat het advies voor deze fictieve aanvraag kort samen: {content}',
            'prompt.monument' => 'Controleer voor deze oefencasus of {street} {house_number} voorkomt in deze lijst: {monument_addresses}',
            'prompt.artikelvoorstel' => "Kies relevante artikelsleutels voor deze fictieve aanvraag.\n{standaard_regel}\nAanvraag: {original_application_details}\nSamenvatting: {application_details}\nExtra: {extra_information}\nArtikelen: {lijst}",
            'prompt.artikelvoorstel.standaard' => 'Neem deze standaardartikelen mee: {titels}',
            'prompt.toets' => "Toets de fictieve aanvraag aan artikel {key}: {text}\n{plan_blok}\nAanvraag: {original_application_details}\nSamenvatting: {application_details}\nBouwwerk: {construction_designation}\nExtra: {extra_information}",
            'prompt.toets.plan' => 'Neem deze begrippen en meetregels uit het fictieve plan mee: {plan_context}',
        ];

        foreach ($prompts as $sleutel => $waarde) {
            if (! AppSetting::bestaat($sleutel)) {
                AppSetting::put($sleutel, $waarde, 'seed', notitie: 'Fictief voorbeeld voor de lokale demo');
            }
        }
    }
}
