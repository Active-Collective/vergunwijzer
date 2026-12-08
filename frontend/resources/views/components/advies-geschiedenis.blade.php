@php /** @var \Illuminate\Support\Collection<int, \App\Models\ApplicationAdvice> $adviezen */ @endphp
<div class="flex flex-col gap-2">
    @foreach ($adviezen as $advies)
        @php
            $nummer = ($totaal ?? $adviezen->count()) - $loop->index;
            $adviesHtml = \App\Support\AdviesWeergave::tekst($advies->advice_output);
            $aantal = $advies->feedbacks->count();
        @endphp
        <details class="rounded-[9px] border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900" @if ($loop->first && $aantal > 0) open @endif>
            <summary class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm">
                <strong class="font-semibold text-gray-950 dark:text-white">Advies {{ $nummer }}</strong>
                <span class="text-gray-500 dark:text-gray-400">{{ $advies->created_at?->format('d-m-Y H:i') }}</span>
                @if ($advies->activity)
                    <span class="text-gray-500 dark:text-gray-400">· {{ \App\Support\AdviesInvoer::samenvatting($advies)['Activiteit'] ?? $advies->activity }}</span>
                @endif
                @if ($loop->first)
                    <x-filament::badge size="sm" color="info">laatste</x-filament::badge>
                @endif
                <span class="ms-auto">
                    <x-filament::badge size="sm" :color="$aantal ? 'warning' : 'gray'">{{ $aantal }} feedback</x-filament::badge>
                </span>
            </summary>
            <div class="border-t border-gray-100 px-4 pb-4 pt-3 dark:border-white/5">
                @include('components.advies-context', ['advies' => $advies, 'adviesHtml' => $adviesHtml, 'toonFeedback' => true])
            </div>
        </details>
    @endforeach
    @if (($totaal ?? 0) > $adviezen->count())
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Alleen de laatste {{ $adviezen->count() }} van {{ $totaal }} adviezen worden hier getoond. De feedback bij oudere adviezen staat in het overzicht Feedback.</p>
    @endif
</div>
