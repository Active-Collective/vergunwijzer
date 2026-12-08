{{-- Alleen pollen terwijl er iets loopt: elke poll bouwt delen van het formulier opnieuw op. --}}
@php($bezig = $isGenerating || $isFetching || ($this->isGeneratingAdvice ?? false) || ($this->isFetchingDetails ?? false))
<div @if($bezig) wire:poll.3000ms="pollAdviceStatus" @endif>
    @if ($isGenerating || $isFetching)
        <div class="flex items-center gap-3 rounded-xl bg-primary-50 px-4 py-3 ring-1 ring-primary-600/20 dark:bg-primary-500/10 dark:ring-primary-400/30" data-testid="{{ $isGenerating ? 'advies-bezig' : 'ophalen-bezig' }}" role="status">
            <x-filament::loading-indicator class="size-5 shrink-0 text-primary-600 dark:text-primary-400" />
            <div>
                <p class="text-sm font-semibold text-primary-700 dark:text-primary-400">{{ $isGenerating ? 'Advies wordt gegenereerd' : 'Data wordt opgehaald' }}</p>
                <p class="text-xs text-primary-700/80 dark:text-primary-400/80">{{ $isGenerating ? 'Dit kan enkele minuten duren. De pagina vernieuwt automatisch.' : 'Dit kan even duren. De pagina vernieuwt automatisch.' }}</p>
            </div>
        </div>
    @endif
</div>
