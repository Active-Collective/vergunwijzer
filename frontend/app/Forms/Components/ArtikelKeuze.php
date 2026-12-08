<?php

namespace App\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Support\Enums\Size;
use Illuminate\Support\HtmlString;

/**
 * Keuze van de getoetste artikelen, per plan en bestemming gegroepeerd (ArtikelSelectie::groepen).
 * De state is een lijst sleutels ("{vlakId}|{titel}"), net als bij een CheckboxList.
 */
class ArtikelKeuze extends Field
{
    protected string $view = 'forms.components.artikel-keuze';

    protected array|Closure $groepen = [];

    protected ?Closure $artikelTekst = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerActions([fn (self $component): Action => $component->getArtikelTekstAction()]);
    }

    /** Geeft de opgemaakte tekst (html) van het artikel met de gegeven `$sleutel`; getoond in een modal. */
    public function artikelTekst(Closure $callback): static
    {
        $this->artikelTekst = $callback;

        return $this;
    }

    public function getArtikelTekstAction(): Action
    {
        return Action::make('artikelTekst')
            ->iconButton()
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->size(Size::Small)
            ->tooltip('Artikeltekst bekijken')
            ->modalHeading(fn (array $arguments) => $arguments['titel'] ?? 'Artikel')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Sluiten')
            ->modalContent(fn (array $arguments) => new HtmlString(
                '<style>.at .onderdeel{margin-top:.5rem;padding-left:.75rem;border-left:2px solid color-mix(in srgb,currentColor 15%,transparent)}.at ol{list-style:decimal;padding-left:1.25rem;margin-top:.25rem}.at{font-size:.875rem;line-height:1.5}</style>'
                .'<div class="at">'.($this->artikelTekst ? $this->evaluate($this->artikelTekst, ['sleutel' => $arguments['sleutel'] ?? '']) : '').'</div>'
            ));
    }

    public function groepen(array|Closure $groepen): static
    {
        $this->groepen = $groepen;

        return $this;
    }

    public function getGroepen(): array
    {
        return $this->evaluate($this->groepen);
    }
}
