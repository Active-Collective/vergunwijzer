{{-- Eén artikel met zijn onderdelen en uitkomsten; onderdeel van advies-overzicht. --}}
<article class="overflow-hidden rounded-[9px] border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
    <header class="border-b border-gray-100 bg-gray-50 px-4 py-2 dark:border-white/5 dark:bg-white/5">
        <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
            {{ $artikel }}
            @if ($bestemming !== '')
                <span class="font-normal text-gray-500 dark:text-gray-400">· {{ $bestemming }}</span>
            @endif
        </h4>
    </header>
    <div class="divide-y divide-gray-100 dark:divide-white/5">
        @foreach ($onderdelen as $o)
            <div class="flex flex-wrap items-start gap-x-3 gap-y-1.5 px-4 py-2.5" data-uitkomst="{{ $o['uitkomst'] }}">
                <span class="w-10 shrink-0 text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $o['onderdeel'] ?: '–' }}</span>
                {{-- Vaste kolombreedte, zodat de toelichting bij elke uitkomst op dezelfde lijn begint. --}}
                <span class="flex w-40 shrink-0"><x-filament::badge size="sm" :color="$stijl[$o['uitkomst']]['kleur']" :icon="$stijl[$o['uitkomst']]['icoon']">{{ $labels[$o['uitkomst']] }}</x-filament::badge></span>
                <div class="min-w-0 flex-1 basis-60 text-sm text-gray-700 dark:text-gray-300">
                    {{ $o['toelichting'] }}
                    @if ($o['berekend'])
                        <x-filament::badge size="sm" color="gray" class="ms-1 inline-flex" title="Vergeleken in code, niet door de AI">berekend</x-filament::badge>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
    @if ($tekst !== null)
        <details class="border-t border-gray-100 px-4 py-2 dark:border-white/5">
            <summary class="cursor-pointer text-xs font-semibold text-gray-600 hover:text-primary-600 dark:text-gray-400 dark:hover:text-primary-400">Volledige artikeltekst</summary>
            <div class="mt-2">{!! $tekst !!}</div>
        </details>
    @endif
</article>
