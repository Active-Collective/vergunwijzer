@php
    $stijl = [
        'danger' => ['vlak' => 'bg-danger-50 ring-danger-600/20 dark:bg-danger-500/10 dark:ring-danger-400/30', 'tekst' => 'text-danger-700 dark:text-danger-400', 'kleur' => 'danger', 'icoon' => 'heroicon-o-exclamation-triangle'],
        'warning' => ['vlak' => 'bg-warning-50 ring-warning-600/20 dark:bg-warning-500/10 dark:ring-warning-400/30', 'tekst' => 'text-warning-700 dark:text-warning-400', 'kleur' => 'warning', 'icoon' => 'heroicon-o-exclamation-triangle'],
        'info' => ['vlak' => 'bg-primary-50 ring-primary-600/20 dark:bg-primary-500/10 dark:ring-primary-400/30', 'tekst' => 'text-primary-700 dark:text-primary-400', 'kleur' => 'info', 'icoon' => 'heroicon-o-information-circle'],
    ][$variant ?? 'info'];
@endphp

<div class="flex gap-3 rounded-xl p-4 ring-1 {{ $stijl['vlak'] }}" data-testid="melding-{{ $variant ?? 'info' }}">
    <x-filament::icon :icon="$stijl['icoon']" class="size-6 shrink-0 {{ $stijl['tekst'] }}" />
    <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <h3 class="text-sm font-semibold {{ $stijl['tekst'] }}">{{ $titel }}</h3>
            @isset($badge)
                <x-filament::badge size="sm" :color="$stijl['kleur']">{{ $badge }}</x-filament::badge>
            @endisset
        </div>
        <div class="mt-1 text-sm text-gray-700 dark:text-gray-300">
            @isset($view)
                @include($view, $viewData ?? [])
            @else
                {{ $tekst }}
            @endisset
        </div>
        @if (! empty($bestanden))
            <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($bestanden as $bestand)
                    <a class="flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-gray-950 ring-1 ring-gray-950/10 hover:ring-primary-600 dark:bg-gray-900 dark:text-white dark:ring-white/10 dark:hover:ring-primary-400" href="{{ $bestand['url'] }}" download="{{ $bestand['bestand'] }}">
                        <x-filament::icon icon="heroicon-o-arrow-down-tray" class="size-5 shrink-0 {{ $stijl['tekst'] }}" />
                        <span>{{ $bestand['naam'] }}<small class="block text-xs text-gray-500 dark:text-gray-400">PDF{{ $bestand['omvang'] ? ' · '.$bestand['omvang'] : '' }}</small></span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</div>
