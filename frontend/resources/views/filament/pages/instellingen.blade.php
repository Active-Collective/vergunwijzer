<x-filament-panels::page>
    @php
        $bronLabel = ['seed' => 'standaard (seed)', 'scherm' => 'scherm', 'herstel' => 'teruggezet'];
        $bronKleur = ['seed' => 'gray', 'scherm' => 'info', 'herstel' => 'warning'];
        $paneel = 'flex min-h-0 flex-col overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10';
        $ingesteld = $huidig !== null && $huidig['versies'] !== [];
    @endphp

    @if ($this->overzicht['melding'])
        <x-filament::section data-testid="quickscan-melding">
            <p class="text-sm text-warning-600 dark:text-warning-400">{{ $this->overzicht['melding'] }}</p>
        </x-filament::section>
    @endif

    @if ($this->certificaat)
        @php
            $cert = $this->certificaat;
            $aanwezig = ($cert['aanwezig'] ?? false) && isset($cert['geldig_tot'], $cert['dagen']);
            $dagen = $cert['dagen'] ?? null;
            $kleur = ! $aanwezig || $dagen < 0 ? 'text-danger-600 dark:text-danger-400' : ($dagen < 30 ? 'text-warning-600 dark:text-warning-400' : 'text-gray-600 dark:text-gray-300');
        @endphp
        <div data-testid="certificaat" class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-white px-4 py-2.5 text-sm shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <x-filament::icon icon="heroicon-m-shield-check" class="h-5 w-5 {{ $kleur }}" />
            <span class="font-medium text-gray-950 dark:text-white">PKIoverheid-certificaat (DSO)</span>
            <span class="{{ $kleur }}">
                @if (! $aanwezig)
                    ontbreekt of is onleesbaar in de quickscan; aanvragen ophalen uit DSO werkt dan niet.
                @else
                    {{ $dagen < 0 ? 'verlopen op' : 'geldig tot' }} {{ \Illuminate\Support\Carbon::parse($cert['geldig_tot'])->format('d-m-Y') }}
                    ({{ $dagen < 0 ? 'al '.abs($dagen).' dagen verlopen' : 'nog '.$dagen.' dagen' }}){{ $dagen < 30 ? '. Vervang het bestand op de server van de quickscan.' : '' }}
                @endif
            </span>
            <span class="text-xs text-gray-400 dark:text-gray-500">Alleen lezen: het bestand beheer je op de server.</span>
        </div>
    @endif

    @if ($this->mqStatus)
        @php
            $mq = $this->mqStatus;
            $verbonden = $mq['bereikbaar'] ?? false;
            $consumers = (int) ($mq['consumers'] ?? 0);
            $goed = $verbonden && ($mq['queue_bestaat'] ?? false) && $consumers >= 1;
            $kleur = $goed ? 'text-gray-600 dark:text-gray-300' : ($verbonden ? 'text-warning-600 dark:text-warning-400' : 'text-danger-600 dark:text-danger-400');
        @endphp
        <div data-testid="mq-status" data-ok="{{ $goed ? 'ja' : 'nee' }}" class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-white px-4 py-2.5 text-sm shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <x-filament::icon icon="heroicon-m-arrows-right-left" class="h-5 w-5 {{ $kleur }}" />
            <span class="font-medium text-gray-950 dark:text-white">Berichtenbroker (RabbitMQ)</span>
            <span class="{{ $kleur }}">
                @if (! $verbonden)
                    {{ $mq['fout'] ?? 'niet bereikbaar.' }}
                @elseif (! ($mq['queue_bestaat'] ?? false))
                    verbonden, maar de queue bestaat niet. Start de LLM-worker of controleer de queuenaam in de instelling mq.
                @elseif ($consumers < 1)
                    verbonden, maar de queue heeft geen consumer: de LLM-worker draait niet, dus een advies mislukt.
                @else
                    verbonden, {{ $consumers }} {{ $consumers === 1 ? 'consumer' : 'consumers' }} op de queue, {{ (int) ($mq['berichten'] ?? 0) }} {{ (int) ($mq['berichten'] ?? 0) === 1 ? 'bericht' : 'berichten' }} in de wachtrij.
                @endif
            </span>
            <span class="text-xs text-gray-400 dark:text-gray-500">Gebruikersnaam, wachtwoord en CA-bestand staan op de server van de quickscan.</span>
        </div>
    @endif

    {{-- De pagina zelf scrolt niet: de twee panelen vullen de ruimte onder de kop en scrollen elk apart (vanaf lg). --}}
    <div x-data="{ hoogte: null, meet() { this.hoogte = window.innerWidth >= 1024 ? Math.max(360, window.innerHeight - this.$el.getBoundingClientRect().top - 32) : null } }"
        x-init="meet()" x-on:resize.window="meet()"
        :style="hoogte ? 'height:' + hoogte + 'px' : ''"
        class="grid grid-cols-1 gap-4 lg:grid-cols-[16rem_minmax(0,1fr)] xl:grid-cols-[22rem_minmax(0,1fr)]">

        {{-- Lijst met instellingen --}}
        <aside class="{{ $paneel }} max-h-96 lg:max-h-none">
            <div class="shrink-0 border-b border-gray-200 p-3 dark:border-white/10">
                <x-filament::input.wrapper inline-prefix prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="search" wire:model.live.debounce.300ms="zoek" placeholder="Zoek een instelling" />
                </x-filament::input.wrapper>
            </div>
            <nav class="flex min-h-0 flex-1 flex-col overflow-y-auto overflow-x-hidden pb-3">
                @forelse ($this->overzicht['groepen'] as $groep => $sleutels)
                    <div wire:key="groep-{{ $groep }}">
                        <div class="sticky top-0 z-10 flex items-center justify-between border-b border-gray-100 bg-gray-50/95 px-4 py-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 backdrop-blur dark:border-white/5 dark:bg-gray-900/95 dark:text-gray-400">
                            <span>{{ $groep }}</span>
                            <span class="font-normal normal-case tracking-normal">{{ count($sleutels) }}</span>
                        </div>
                        <ul class="flex flex-col gap-0.5 px-2 py-1.5">
                            @foreach ($sleutels as $item)
                                @php $k = $item['key']; @endphp
                                <li wire:key="sleutel-{{ $k }}">
                                    <button type="button" wire:click="kies(@js($k))"
                                        @class([
                                            'block w-full rounded-lg border-s-2 px-3 py-2 text-start transition',
                                            'border-primary-600 bg-primary-50 text-primary-700 dark:bg-white/5 dark:text-primary-400' => $sleutel === $k,
                                            'border-transparent text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5' => $sleutel !== $k,
                                        ])>
                                        <span class="flex items-center justify-between gap-2">
                                            <span class="text-sm font-medium">{{ $item['titel'] }}</span>
                                            @if (! $item['ingesteld'])
                                                <x-filament::badge size="sm" color="gray" class="shrink-0" title="Er is nog geen waarde opgeslagen">niet ingesteld</x-filament::badge>
                                            @elseif ($item['afwijkt'])
                                                <x-filament::badge size="sm" color="warning" class="shrink-0" title="Wijkt af van de standaardwaarde">aangepast</x-filament::badge>
                                            @endif
                                        </span>
                                        <span class="block truncate font-mono text-xs font-normal text-gray-400 dark:text-gray-500">{{ $k }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <div class="flex flex-col items-center gap-2 px-4 py-10 text-center">
                        <x-filament::icon icon="heroicon-o-magnifying-glass" class="size-8 text-gray-300 dark:text-gray-600" />
                        <p class="text-sm text-gray-500 dark:text-gray-400">Geen instellingen gevonden.</p>
                        @if (trim($zoek) !== '')
                            <button type="button" wire:click="$set('zoek', '')" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Zoekopdracht wissen</button>
                        @endif
                    </div>
                @endforelse
            </nav>
        </aside>

        {{-- Editor --}}
        <section class="{{ $paneel }}">
            @if ($sleutel === null)
                <div class="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
                    <span class="flex size-12 items-center justify-center rounded-full bg-gray-100 dark:bg-white/5">
                        <x-filament::icon icon="heroicon-o-adjustments-horizontal" class="size-6 text-gray-400 dark:text-gray-500" />
                    </span>
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-300">Kies links een instelling om te bewerken.</p>
                    <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">Wijzigingen worden bewaard als nieuwe versie; je kunt altijd terug naar een eerdere versie of naar de standaard.</p>
                </div>
            @elseif ($huidig === null)
                <div class="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-8 text-warning-500" />
                    <p class="text-sm text-gray-500 dark:text-gray-400">Deze instelling kon niet worden geladen.</p>
                </div>
            @else
                <header class="shrink-0 border-b border-gray-200 px-6 py-4 dark:border-white/10">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $huidig['titel'] }}</h2>
                        @if ($this->gewijzigd)
                            <x-filament::badge size="sm" color="warning" icon="heroicon-m-pencil-square">Niet-opgeslagen wijzigingen</x-filament::badge>
                        @elseif (! $ingesteld)
                            <x-filament::badge size="sm" color="gray" icon="heroicon-m-minus-circle">Nog niet ingesteld</x-filament::badge>
                        @elseif ($this->afwijkt)
                            <x-filament::badge size="sm" color="info" icon="heroicon-m-check-circle">Opgeslagen, afwijkend van standaard</x-filament::badge>
                        @else
                            <x-filament::badge size="sm" color="success" icon="heroicon-m-check-circle">Opgeslagen, standaardwaarde</x-filament::badge>
                        @endif
                    </div>
                    @if ($huidig['omschrijving'])
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $huidig['omschrijving'] }}</p>
                    @endif
                    <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                        <span class="inline-flex items-center gap-1.5" title="Technische sleutel">
                            <x-filament::icon icon="heroicon-m-key" class="size-3.5" />
                            <code class="font-mono">{{ $sleutel }}</code>
                        </span>
                        @if ($huidig['stappen'])
                            <span data-testid="stappen">Gebruikt in stap: {{ implode(' en ', $huidig['stappen']) }}</span>
                        @elseif ($huidig['stappen'] === [])
                            <span data-testid="stappen">Wordt door de quickscan nergens gebruikt.</span>
                        @endif
                    </div>
                </header>

                <div x-data="{
                        voegIn(code) {
                            const t = this.$refs.tekst;
                            if (! t) return;
                            const s = t.selectionStart ?? t.value.length;
                            const e = t.selectionEnd ?? s;
                            t.focus();
                            t.setRangeText(code, s, e, 'end');
                            t.dispatchEvent(new Event('input', { bubbles: true }));
                        },
                    }"
                    class="flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto overflow-x-hidden px-6 py-5">

                    @if ($huidig['placeholders'])
                        @php
                            $onbekend = array_values(array_diff($this->gevonden, $huidig['placeholders']));
                            $ontbreekt = count(array_diff($huidig['placeholders'], $this->gevonden));
                        @endphp
                        <div data-testid="placeholders" class="flex flex-col gap-2">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    Deze <strong class="font-semibold text-gray-950 dark:text-white">placeholders</strong> vult de quickscan bij elke aanvraag in.
                                    Klik om er een op de cursor in te voegen.
                                </p>
                                <span @class(['text-xs font-medium', 'text-danger-600 dark:text-danger-400' => $ontbreekt > 0 || $onbekend, 'text-success-600 dark:text-success-400' => $ontbreekt === 0 && ! $onbekend])>
                                    {{ count($huidig['placeholders']) - $ontbreekt }} van {{ count($huidig['placeholders']) }} ingevuld
                                </span>
                            </div>
                            <ul class="flex flex-wrap gap-1.5">
                                @foreach ($huidig['placeholders'] as $p)
                                    @php $erin = in_array($p, $this->gevonden, true); @endphp
                                    <li wire:key="ph-{{ $p }}">
                                        <button type="button" x-on:click="voegIn(@js('{'.$p.'}'))"
                                            title="{{ $huidig['placeholder_uitleg'][$p] ?? '' }}{{ $erin ? '' : ' (staat nog niet in de tekst)' }}"
                                            @class([
                                                'inline-flex items-center gap-1 rounded-md px-2 py-0.5 font-mono text-xs ring-1 ring-inset transition',
                                                'bg-success-50 text-success-700 ring-success-600/20 hover:bg-success-100 dark:bg-success-500/10 dark:text-success-400 dark:ring-success-400/30' => $erin,
                                                'bg-danger-50 text-danger-700 ring-danger-600/20 hover:bg-danger-100 dark:bg-danger-500/10 dark:text-danger-400 dark:ring-danger-400/30' => ! $erin,
                                            ])>
                                            <x-filament::icon :icon="$erin ? 'heroicon-m-check-circle' : 'heroicon-m-plus-circle'" class="size-3.5" />
                                            {{ '{'.$p.'}' }}
                                        </button>
                                    </li>
                                @endforeach
                                @foreach ($onbekend as $p)
                                    <li wire:key="onbekend-{{ $p }}">
                                        <span class="inline-flex items-center gap-1 rounded-md bg-danger-50 px-2 py-0.5 font-mono text-xs text-danger-700 ring-1 ring-inset ring-danger-600/20 dark:bg-danger-500/10 dark:text-danger-400 dark:ring-danger-400/30">
                                            <x-filament::icon icon="heroicon-m-question-mark-circle" class="size-3.5" />
                                            {{ '{'.$p.'}' }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            @foreach ($onbekend as $p)
                                <p class="text-sm text-danger-600 dark:text-danger-400"><code class="font-mono">{{ '{'.$p.'}' }}</code> Bestaat niet: haal deze weg of schrijf hem anders (letterlijke accolades typ je dubbel: &#123;&#123; en &#125;&#125;).</p>
                            @endforeach
                            @if (array_filter($huidig['placeholder_uitleg']))
                                <details class="group text-sm">
                                    <summary class="inline-flex cursor-pointer items-center gap-1 text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                                        <x-filament::icon icon="heroicon-m-chevron-right" class="size-4 transition group-open:rotate-90" />
                                        Wat betekenen ze?
                                    </summary>
                                    <dl class="mt-2 grid grid-cols-1 gap-x-4 gap-y-1 ps-5 sm:grid-cols-[max-content_minmax(0,1fr)]">
                                        @foreach ($huidig['placeholders'] as $p)
                                            <dt class="font-mono text-gray-950 dark:text-white">{{ '{'.$p.'}' }}</dt>
                                            <dd class="mb-1.5 text-gray-500 sm:mb-0 dark:text-gray-400">{{ $huidig['placeholder_uitleg'][$p] ?? '' }}</dd>
                                        @endforeach
                                    </dl>
                                </details>
                            @endif
                        </div>
                    @endif

                    <div class="flex flex-col gap-4">
                        @if (\App\Support\InstellingRegels::keuzes($sleutel) !== [])
                            <div class="flex flex-col gap-1.5" data-testid="keuze">
                                <x-filament::input.wrapper :valid="! $foutmelding">
                                    <x-filament::input.select wire:model.live="waarde">
                                        @if ($waarde === '')
                                            <option value="" disabled>Kies een versie</option>
                                        @endif
                                        @foreach (\App\Support\InstellingRegels::keuzes($sleutel) as $optie => $uitleg)
                                            <option value="{{ $optie }}">{{ $uitleg }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </div>
                        @elseif ($invoer === [])
                            <div class="flex flex-col gap-1.5">
                                <x-filament::input.wrapper :valid="! $this->controle && ! $foutmelding">
                                    <textarea x-ref="tekst" wire:model.live.debounce.400ms="waarde" rows="12" spellcheck="false"
                                        class="fi-input block min-h-64 w-full field-sizing-content resize-none border-none bg-transparent px-4 py-3 font-mono text-sm leading-relaxed text-gray-950 outline-none placeholder:text-gray-400 focus:ring-0 dark:text-white"></textarea>
                                </x-filament::input.wrapper>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ number_format(mb_strlen($waarde), 0, ',', '.') }} tekens · {{ substr_count($waarde, "\n") + 1 }} regels
                                </div>
                            </div>
                        @else
                            @foreach ($invoer as $veld => $_)
                                @php
                                    $soort = $huidig['vorm']['type'] === 'lijst' ? 'lijst' : ($huidig['vorm']['velden'][$veld] ?? 'tekst');
                                    $label = $veld === 'items' ? 'Items' : ucfirst(str_replace('_', ' ', $veld));
                                @endphp
                                <div wire:key="veld-{{ $veld }}" class="flex flex-col gap-1.5">
                                    <label class="text-sm font-medium text-gray-950 dark:text-white">{{ $label }}
                                        @if ($soort === 'lijst')<span class="font-normal text-gray-500 dark:text-gray-400">(één per regel)</span>@endif
                                    </label>
                                    @if ($sleutel === 'huisstijl' && in_array($veld, ['logo', 'favicon'], true))
                                        <div class="flex flex-wrap items-center gap-3" data-testid="afbeelding-{{ $veld }}">
                                            <img src="{{ \App\Support\Huisstijl::url($invoer[$veld] !== '' ? $invoer[$veld] : config('branding.'.$veld)) }}" alt="{{ $label }}" class="h-12 max-w-48 rounded-lg bg-gray-50 object-contain p-1.5 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
                                            <input type="file" wire:model="uploads.{{ $veld }}" accept=".png,.jpg,.jpeg,.webp,.svg" class="text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-gray-700 hover:file:bg-gray-200 dark:text-gray-300 dark:file:bg-white/10 dark:file:text-gray-200">
                                            @if ($invoer[$veld] !== '')
                                                <x-filament::button color="gray" size="sm" wire:click="verwijderAfbeelding('{{ $veld }}')">Standaard gebruiken</x-filament::button>
                                            @endif
                                        </div>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">png, jpg, webp of svg, maximaal 256 KB. {{ $veld === 'logo' ? 'De afbeelding bevat zelf de naam; het veld Naam bepaalt alleen de paginatitel.' : '' }}</p>
                                    @elseif ($soort === 'ja_nee')
                                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                            <x-filament::input.checkbox wire:model.live="invoer.{{ $veld }}" />
                                            Aan
                                        </label>
                                    @else
                                        <x-filament::input.wrapper :valid="! $foutmelding">
                                            @if ($soort === 'lijst')
                                                <textarea wire:model.live.debounce.400ms="invoer.{{ $veld }}" rows="{{ max(3, min(10, substr_count($invoer[$veld], "\n") + 2)) }}"
                                                    class="fi-input block w-full resize-y border-none bg-transparent px-4 py-3 font-mono text-sm leading-relaxed text-gray-950 outline-none focus:ring-0 dark:text-white"></textarea>
                                            @else
                                                <x-filament::input :type="$soort === 'getal' ? 'number' : 'text'" wire:model.live.debounce.400ms="invoer.{{ $veld }}" class="font-mono" />
                                            @endif
                                        </x-filament::input.wrapper>
                                    @endif
                                </div>
                            @endforeach
                        @endif

                        @if ($this->controle)
                            <div class="flex items-start gap-2 rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                                <x-filament::icon icon="heroicon-m-exclamation-circle" class="mt-0.5 size-4 shrink-0" />
                                <p data-testid="controle">{{ $this->controle }}</p>
                            </div>
                        @endif
                        @if ($foutmelding)
                            <div class="flex items-start gap-2 rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                                <x-filament::icon icon="heroicon-m-x-circle" class="mt-0.5 size-4 shrink-0" />
                                <p data-testid="foutmelding">{{ $foutmelding }}</p>
                            </div>
                        @endif
                    </div>

                    {{-- Versies: ingeklapt tot je ze nodig hebt --}}
                    <div x-data="{ open: @js($bekijkId !== null) }" class="border-t border-gray-200 pt-4 dark:border-white/10">
                        <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open"
                            class="flex w-full items-center gap-2 text-start text-sm font-semibold text-gray-950 dark:text-white">
                            <x-filament::icon icon="heroicon-m-chevron-right" class="size-4 text-gray-400 transition" x-bind:class="open && 'rotate-90'" />
                            Versies
                            <x-filament::badge size="sm" color="gray">{{ count($huidig['versies']) }}</x-filament::badge>
                        </button>

                        <div x-show="open" x-cloak class="mt-4">
                            @if ($huidig['versies'] === [])
                                <p class="text-sm text-gray-500 dark:text-gray-400">Er zijn nog geen versies. De eerste keer opslaan maakt de eerste versie.</p>
                            @else
                                <ol class="ms-1.5 border-s border-gray-200 dark:border-white/10">
                                    @foreach ($huidig['versies'] as $versie)
                                        <li wire:key="versie-{{ $versie['id'] }}" class="relative ps-6 pb-5 last:pb-0">
                                            <span @class([
                                                'absolute -start-1.5 top-1.5 size-3 rounded-full ring-4 ring-white dark:ring-gray-900',
                                                'bg-success-500' => $loop->first,
                                                'bg-gray-300 dark:bg-gray-600' => ! $loop->first,
                                            ])></span>
                                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                                                <span class="font-medium text-gray-950 dark:text-white">#{{ $versie['id'] }}</span>
                                                @if ($loop->first)
                                                    <x-filament::badge size="sm" color="success">huidig</x-filament::badge>
                                                @endif
                                                <x-filament::badge size="sm" :color="$bronKleur[$versie['bron']] ?? 'gray'">{{ $bronLabel[$versie['bron']] ?? $versie['bron'] }}</x-filament::badge>
                                                <span class="text-gray-500 dark:text-gray-400">
                                                    {{ $versie['wanneer'] ? \Illuminate\Support\Carbon::parse($versie['wanneer'])->timezone(config('app.timezone'))->format('d-m-Y H:i') : '' }}
                                                    · {{ $versie['door'] ?? 'onbekend' }}
                                                </span>
                                                @unless ($loop->first)
                                                    <span class="ms-auto flex items-center gap-2">
                                                        <x-filament::button size="xs" color="gray" wire:click="bekijk({{ $versie['id'] }})">{{ $bekijkId === $versie['id'] ? 'Verberg verschil' : 'Toon verschil' }}</x-filament::button>
                                                        <x-filament::button size="xs" color="gray" wire:click="terugzetten({{ $versie['id'] }})"
                                                            wire:confirm="Deze versie terugzetten?">Terugzetten</x-filament::button>
                                                    </span>
                                                @endunless
                                            </div>
                                            @if ($versie['notitie'])
                                                <p class="mt-1 text-sm italic text-gray-500 dark:text-gray-400">&ldquo;{{ $versie['notitie'] }}&rdquo;</p>
                                            @endif

                                            @if ($bekijkId === $versie['id'])
                                                @php
                                                    $regels = $this->verschil;
                                                    $aantal = count($regels);
                                                    $erbij = count(array_filter($regels, fn ($r) => $r['soort'] === 'nieuw'));
                                                    $weg = count(array_filter($regels, fn ($r) => $r['soort'] === 'weg'));
                                                    // alleen de wijzigingen met twee regels context; lange stukken ongewijzigde tekst worden samengevat
                                                    $zichtbaar = array_fill(0, $aantal, false);
                                                    foreach ($regels as $i => $r) {
                                                        if ($r['soort'] !== 'gelijk') {
                                                            for ($j = max(0, $i - 2); $j <= min($aantal - 1, $i + 2); $j++) {
                                                                $zichtbaar[$j] = true;
                                                            }
                                                        }
                                                    }
                                                    $rijen = [];
                                                    $overgeslagen = 0;
                                                    foreach ($regels as $i => $r) {
                                                        if ($zichtbaar[$i]) {
                                                            if ($overgeslagen > 0) {
                                                                $rijen[] = ['soort' => 'samen', 'tekst' => $overgeslagen];
                                                                $overgeslagen = 0;
                                                            }
                                                            $rijen[] = $r;
                                                        } else {
                                                            $overgeslagen++;
                                                        }
                                                    }
                                                    if ($overgeslagen > 0) {
                                                        $rijen[] = ['soort' => 'samen', 'tekst' => $overgeslagen];
                                                    }
                                                @endphp
                                                <div class="mt-3" data-testid="verschil">
                                                    <p class="mb-2 flex flex-wrap items-center gap-x-3 text-xs text-gray-500 dark:text-gray-400">
                                                        <span>Deze versie naar de huidige tekst:</span>
                                                        <span class="font-medium text-success-600 dark:text-success-400">+{{ $erbij }} erbij</span>
                                                        <span class="font-medium text-danger-600 dark:text-danger-400">&minus;{{ $weg }} weg</span>
                                                    </p>
                                                    @if ($erbij + $weg === 0)
                                                        <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">Geen verschil met de huidige tekst.</p>
                                                    @else
                                                        <div class="max-h-80 overflow-auto rounded-lg bg-white font-mono text-xs leading-5 ring-1 ring-gray-950/10 dark:bg-gray-950 dark:ring-white/10">
                                                            @foreach ($rijen as $regel)
                                                                @if ($regel['soort'] === 'samen')
                                                                    <div class="bg-gray-50 px-3 py-0.5 text-center text-gray-400 dark:bg-white/5 dark:text-gray-500">{{ $regel['tekst'] }} ongewijzigde {{ $regel['tekst'] === 1 ? 'regel' : 'regels' }}</div>
                                                                @else
                                                                    <div @class([
                                                                        'flex',
                                                                        'bg-danger-50 text-danger-800 dark:bg-danger-500/15 dark:text-danger-300' => $regel['soort'] === 'weg',
                                                                        'bg-success-50 text-success-800 dark:bg-success-500/15 dark:text-success-300' => $regel['soort'] === 'nieuw',
                                                                        'text-gray-500 dark:text-gray-400' => $regel['soort'] === 'gelijk',
                                                                    ])>

                                                                        <span class="min-w-0 flex-1 whitespace-pre-wrap break-words px-3">{{ $regel['soort'] === 'nieuw' ? '+ ' : ($regel['soort'] === 'weg' ? '− ' : '') }}{{ $regel['tekst'] }}</span>
                                                                    </div>
                                                                @endif
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            @endif
                        </div>
                    </div>
                </div>

                <footer class="flex shrink-0 flex-wrap items-center gap-3 border-t border-gray-200 bg-gray-50 px-6 py-3 dark:border-white/10 dark:bg-white/5">
                    <div class="min-w-48 flex-1">
                        <x-filament::input.wrapper>
                            <x-filament::input type="text" wire:model="notitie" placeholder="Notitie bij deze wijziging (optioneel)" />
                        </x-filament::input.wrapper>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::button color="gray" outlined wire:click="terugNaarStandaard" :disabled="! $this->afwijkt"
                            wire:confirm="Terug naar de standaardwaarde (eerste seed-versie)?">Terug naar standaard</x-filament::button>
                        @if ($this->gewijzigd)
                            <x-filament::button color="gray" wire:click="kies(@js($sleutel))" wire:confirm="Je wijzigingen gaan verloren. Doorgaan?">Verwerpen</x-filament::button>
                        @endif
                        <x-filament::button wire:click="opslaan" :disabled="! $this->gewijzigd">Opslaan</x-filament::button>
                    </div>
                </footer>
            @endif
        </section>
    </div>
</x-filament-panels::page>
