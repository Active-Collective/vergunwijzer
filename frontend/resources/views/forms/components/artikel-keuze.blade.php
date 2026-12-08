@php
    $statePath = $getStatePath();
    $gekozen = (array) $getState();
    $totaal = count($gekozen);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .ak-groep{border:1px solid color-mix(in srgb,currentColor 15%,transparent);border-radius:.5rem;margin-bottom:.5rem;overflow:hidden}
        .ak-kop{display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;background:color-mix(in srgb,currentColor 4%,transparent)}
        .ak-kop button.titel{display:flex;align-items:center;gap:.375rem;flex:1;text-align:left;font-weight:600;font-size:.875rem}
        .ak-kop small{font-weight:400;opacity:.65;font-size:.75rem}
        .ak-kop .aantal{font-size:.75rem;opacity:.7}
        .ak-kop .alles{font-size:.75rem;color:var(--primary-600)}
        .ak-chevron{width:1rem;height:1rem;transition:transform .15s}.ak-open .ak-chevron{transform:rotate(90deg)}
        .ak-lijst{padding:.375rem .75rem .5rem}
        .ak-rij{display:flex;align-items:flex-start;gap:.5rem}
        .ak-lijst label{display:flex;flex:1;gap:.5rem;align-items:flex-start;padding:.25rem 0;font-size:.875rem;cursor:pointer}
        .ak-lijst label input{margin-top:.2rem;flex-shrink:0}
        .ak-overig summary{cursor:pointer;font-size:.75rem;font-weight:600;opacity:.7;padding:.25rem 0}
    </style>

    <div>
        @forelse ($getGroepen() as $i => $groep)
            @php
                $sleutels = array_keys($groep['artikelen']);
                $overig = array_keys($groep['overig']);
                $n = count(array_intersect($sleutels, $gekozen));
                $overigGekozen = count(array_intersect($overig, $gekozen));
            @endphp
            {{-- Nieuwe key zodra er iets gekozen is (bijv. door het AI-voorstel): de groep opent dan vanzelf. --}}
            <div
                wire:key="{{ $statePath }}-groep-{{ $i }}-{{ $n + $overigGekozen > 0 ? 'open' : 'dicht' }}"
                x-data="{ open: {{ $n + $overigGekozen > 0 ? 'true' : 'false' }}, sleutels: @js($sleutels) }"
                x-bind:class="open && 'ak-open'"
                class="ak-groep"
            >
                <div class="ak-kop">
                    <button type="button" class="titel" x-on:click="open = ! open">
                        {{ svg('heroicon-m-chevron-right', 'ak-chevron') }}
                        <span>{{ $groep['bestemming'] }} <small>{{ $groep['plan'] }}</small></span>
                    </button>
                    <span class="aantal">{{ $n + $overigGekozen }} gekozen</span>
                    @if ($sleutels !== [])
                        <button
                            type="button"
                            class="alles"
                            x-on:click="
                                const huidig = [...($wire.$get(@js($statePath)) ?? [])]
                                const alleGekozen = sleutels.every((s) => huidig.includes(s))
                                $wire.$set(@js($statePath), alleGekozen ? huidig.filter((s) => ! sleutels.includes(s)) : [...new Set([...huidig, ...sleutels])])
                            "
                        >{{ $n === count($sleutels) ? 'Geen' : 'Alles' }}</button>
                    @endif
                </div>

                <div class="ak-lijst" x-show="open" x-cloak>
                    @foreach ($groep['artikelen'] as $sleutel => $titel)
                        <div class="ak-rij">
                            <label>
                                <input type="checkbox" class="fi-checkbox-input" value="{{ $sleutel }}" wire:model.live="{{ $statePath }}" />
                                <span>{{ $titel }}</span>
                            </label>
                            {{ $getAction('artikelTekst')(['sleutel' => $sleutel, 'titel' => $titel]) }}
                        </div>
                    @endforeach

                    @if ($overig !== [])
                        <details class="ak-overig" @if ($overigGekozen) open @endif>
                            <summary>{{ count($overig) }} overige artikelen (omschrijving, gebruiksregels, afwijken)</summary>
                            @foreach ($groep['overig'] as $sleutel => $titel)
                                <div class="ak-rij">
                                    <label>
                                        <input type="checkbox" class="fi-checkbox-input" value="{{ $sleutel }}" wire:model.live="{{ $statePath }}" />
                                        <span>{{ $titel }}</span>
                                    </label>
                                    {{ $getAction('artikelTekst')(['sleutel' => $sleutel, 'titel' => $titel]) }}
                                </div>
                            @endforeach
                        </details>
                    @endif
                </div>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">Kies eerst een bestemmingsvlak.</p>
        @endforelse
    </div>
</x-dynamic-component>
