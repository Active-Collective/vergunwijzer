<?php

namespace App\Support;

use App\Models\AdviceFeedback;
use Illuminate\Database\Eloquent\Builder;

/** CSV van feedback met de input naar de quick-scan, het gegeven advies en de feedback zelf. */
final class FeedbackExport
{
    public const KOLOMMEN = [
        'feedback_id', 'datum', 'zaakcode', 'dso_nummer', 'activiteit', 'gebruiker',
        'feedback', 'input_samenvatting', 'advies', 'quickscan_aanvraag_json',
    ];

    public static function schrijf($stream, Builder $query): void
    {
        fputcsv($stream, self::KOLOMMEN, ';', '"', '\\');
        $query->with(['advice.application', 'user'])->chunkById(100, function ($feedbacks) use ($stream): void {
            /** @var iterable<AdviceFeedback> $feedbacks */
            foreach ($feedbacks as $feedback) {
                fputcsv($stream, self::rij($feedback), ';', '"', '\\');
            }
        });
    }

    public static function rij(AdviceFeedback $feedback): array
    {
        $advies = $feedback->advice;

        return array_map(self::veilig(...), [
            $feedback->id,
            $feedback->created_at?->format('Y-m-d H:i'),
            $advies?->application?->case_number,
            $advies?->application?->dso_number,
            $advies?->activity,
            $feedback->user?->name,
            $feedback->body,
            collect($advies ? AdviesInvoer::samenvatting($advies) : [])->map(fn ($v, $k) => "$k: $v")->implode("\n"),
            $advies?->advice_output,
            $advies ? AdviesInvoer::volledigeAanvraag($advies) : null,
        ]);
    }

    /** Voorkomt dat een cel als formule wordt uitgevoerd bij het openen in Excel. */
    private static function veilig(mixed $waarde): mixed
    {
        return is_string($waarde) && $waarde !== '' && in_array($waarde[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$waarde : $waarde;
    }
}
