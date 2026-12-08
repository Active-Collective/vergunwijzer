@php
    /** @var array{activiteiten: list<string>, vragen: array<string, string>, bijlagen: list<string>} $aanvraag */
    $rijen = [];
    if ($aanvraag['activiteiten']) {
        $rijen['Activiteiten'] = implode('; ', $aanvraag['activiteiten']);
    }
    foreach ($aanvraag['vragen'] as $vraag => $antwoord) {
        $rijen[$vraag] = $antwoord;
    }
    if ($aanvraag['bijlagen']) {
        $rijen['Bijlagen'] = implode('; ', $aanvraag['bijlagen']);
    }
    // De eerste twee rijen (activiteiten en omschrijving) altijd zichtbaar; de rest klapt open, zodat de aanvraag naast het werk past.
    $zichtbaar = array_slice($rijen, 0, 2, true);
    $rest = array_slice($rijen, 2, null, true);
    $rij = function (string $label, string $waarde): string {
        return '<div class="grid gap-y-0.5 py-2.5"><dt class="text-xs text-gray-500 dark:text-gray-400">'.e($label).'</dt><dd class="text-gray-950 dark:text-white">'.e($waarde).'</dd></div>';
    };
@endphp
<div class="text-sm" data-testid="dso-overzicht">
    @if ($rijen)
        <dl class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($zichtbaar as $label => $waarde){!! $rij($label, $waarde) !!}@endforeach
        </dl>
        @if ($rest)
            <details class="group border-t border-gray-100 dark:border-white/5">
                <summary class="flex cursor-pointer list-none items-center gap-1 py-2.5 text-xs font-semibold text-gray-600 hover:text-primary-600 dark:text-gray-400">
                    <x-filament::icon icon="heroicon-m-chevron-right" class="size-4 transition group-open:rotate-90" />
                    Overige gegevens ({{ count($rest) }})
                </summary>
                <dl class="max-h-[50vh] divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
                    @foreach ($rest as $label => $waarde){!! $rij($label, $waarde) !!}@endforeach
                </dl>
            </details>
        @endif
        @if ($aanvraag['bijlagen'])
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">De inhoud van de bijlagen (tekeningen, berekeningen) wordt niet gelezen en niet meegenomen in de selectie of het advies; alleen de bestandsnamen. Maten die alleen op tekening staan, moeten handmatig worden getoetst.</p>
        @endif
    @else
        <p class="text-gray-500 dark:text-gray-400">Geen bouwgegevens in de aanvraag.</p>
    @endif
</div>
