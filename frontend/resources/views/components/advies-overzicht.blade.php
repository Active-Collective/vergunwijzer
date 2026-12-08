{{-- Uitkomst van het advies per onderdeel. Kleuren: voldoet = success, strijdig = danger, handmatig = warning (zoals de badges elders). --}}
@php
    /** @var array<string, string> $labels */
    $stijl = [
        'voldoet' => [
            'kleur' => 'success', 'icoon' => 'heroicon-m-check-circle',
            'vlak' => 'bg-success-50 ring-success-600/20 dark:bg-success-500/10 dark:ring-success-400/30',
            'tekst' => 'text-success-700 dark:text-success-400',
        ],
        'strijdig' => [
            'kleur' => 'danger', 'icoon' => 'heroicon-m-x-circle',
            'vlak' => 'bg-danger-50 ring-danger-600/20 dark:bg-danger-500/10 dark:ring-danger-400/30',
            'tekst' => 'text-danger-700 dark:text-danger-400',
        ],
        'handmatig' => [
            'kleur' => 'warning', 'icoon' => 'heroicon-m-hand-raised',
            'vlak' => 'bg-warning-50 ring-warning-600/20 dark:bg-warning-500/10 dark:ring-warning-400/30',
            'tekst' => 'text-warning-700 dark:text-warning-400',
        ],
    ];
    $kopje = 'text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
@endphp

<div class="flex flex-col gap-4 text-sm" data-testid="advies-overzicht">
    @if (($deel ?? 'alles') !== 'artikelen')
    <div class="rounded-xl p-4 ring-1 {{ $stijl[$eind]['vlak'] }}" data-testid="advies-oordeel" data-oordeel="{{ $eind }}">
        <div class="flex items-center gap-2 text-xs font-bold uppercase tracking-wide {{ $stijl[$eind]['tekst'] }}">
            <x-filament::icon :icon="$stijl[$eind]['icoon']" class="size-4" />
            {{ $kop }}
        </div>
        <p class="mt-1 text-base font-semibold {{ $stijl[$eind]['tekst'] }}">{{ $oordeel }}</p>
        <div class="mt-3 flex flex-wrap items-center gap-1.5">
            @foreach ($telling as $soort => $t)
                <x-filament::badge size="sm" :color="$stijl[$soort]['kleur']" :icon="$stijl[$soort]['icoon']">{{ $t['label'] }}</x-filament::badge>
            @endforeach
            @if ($gemaaktOp)
                <span class="ms-auto text-xs text-gray-500 dark:text-gray-400">Gemaakt op {{ $gemaaktOp }}</span>
            @endif
        </div>
    </div>
    @endif

    @if (($deel ?? 'alles') !== 'oordeel')
    @foreach ($perPlan as $plan => $artikelen)
        <section class="flex flex-col gap-3">
            @if ($plan !== '')
                <h3 class="{{ $kopje }}">{{ $plan }}</h3>
            @endif
            @foreach ($artikelen as $artikel => [$onderdelen, $bestemming])
                @include('components.advies-artikel', ['artikel' => $artikel, 'bestemming' => $bestemming, 'onderdelen' => $onderdelen, 'tekst' => $teksten[$artikel] ?? null, 'stijl' => $stijl, 'labels' => $labels])
            @endforeach
        </section>
    @endforeach

    @if (! empty($vergunningvrij))
        <section class="flex flex-col gap-3">
            <div>
                <h3 class="{{ $kopje }}">Vergunningvrij bouwen</h3>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Naast de toets aan het bestemmingsplan; ook bij vergunningvrij bouwen blijft het omgevingsplan van toepassing. Niet meegeteld in het oordeel.</p>
            </div>
            @foreach ($vergunningvrij as $blok)
                @include('components.advies-artikel', ['artikel' => $blok['naam'], 'bestemming' => $blok['zin'], 'onderdelen' => $blok['onderdelen'], 'tekst' => null, 'stijl' => $stijl, 'labels' => $labels])
            @endforeach
        </section>
    @endif
    @endif
</div>
