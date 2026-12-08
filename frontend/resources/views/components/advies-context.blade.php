@php
    /** @var \App\Models\ApplicationAdvice $advies */
    $samenvatting = \App\Support\AdviesInvoer::samenvatting($advies);
    $json = \App\Support\AdviesInvoer::volledigeAanvraag($advies);
    $kop = 'mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
@endphp
<div class="flex flex-col gap-5 text-sm text-gray-700 dark:text-gray-300">
    <section>
        <h4 class="{{ $kop }}">Input (naar de quick-scan)</h4>
        @if ($samenvatting)
            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-[max-content_1fr]">
                @foreach ($samenvatting as $label => $waarde)
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="whitespace-pre-wrap">{{ $waarde }}</dd>
                @endforeach
            </dl>
        @endif
        @if ($json)
            <details class="mt-2">
                <summary class="cursor-pointer text-primary-600 hover:underline dark:text-primary-400">Volledige aanvraag (JSON)</summary>
                <pre class="mt-2 max-h-96 overflow-auto whitespace-pre-wrap rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs dark:border-white/10 dark:bg-white/5">{{ $json }}</pre>
            </details>
        @else
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">De exacte aanvraag is bij dit advies niet bewaard (gegenereerd vóór deze functie); alleen de ingevulde velden staan hierboven.</p>
        @endif
    </section>

    <section>
        <h4 class="{{ $kop }}">Gegeven advies</h4>
        <div class="rounded-lg border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
            {!! $adviesHtml !!}
        </div>
    </section>

    @if ($toonFeedback ?? true)
        <section>
            <h4 class="{{ $kop }}">Feedback ({{ $advies->feedbacks->count() }})</h4>
            <div class="flex flex-col gap-2">
                @forelse ($advies->feedbacks as $feedback)
                    <div class="rounded-e-lg border-s-4 border-gray-300 bg-gray-50 px-4 py-3 dark:border-gray-600 dark:bg-white/5">
                        <div class="mb-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $feedback->user?->name ?? 'onbekend' }} · {{ $feedback->created_at?->format('d-m-Y H:i') }}
                        </div>
                        <div class="whitespace-pre-wrap">{{ $feedback->body }}</div>
                    </div>
                @empty
                    <p class="text-gray-500 dark:text-gray-400">Nog geen feedback bij dit advies.</p>
                @endforelse
            </div>
        </section>
    @endif
</div>
