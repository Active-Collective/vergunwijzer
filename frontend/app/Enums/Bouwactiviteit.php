<?php

namespace App\Enums;

/** Wat er gebouwd wordt; de waarde staat als 'activity' bij het advies. */
enum Bouwactiviteit: string
{
    case Dakkapel = 'dakkapel';
    case Dakopbouw = 'dakopbouw';
    case AanEnUitbouw = 'aan_en_uitbouw';

    public function label(): string
    {
        return match ($this) {
            self::Dakkapel => 'Dakkapel',
            self::Dakopbouw => 'Dakopbouw',
            self::AanEnUitbouw => 'Aan- en uitbouw',
        };
    }

    /** @return array<string, string> waarde => label */
    public static function opties(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $a) => [$a->value => $a->label()])->all();
    }

    /** [is_main_building, is_addition_main_building] uit de activiteit en (bij aan- en uitbouw) de keuze. */
    public static function bouwsoortVlaggen(?string $activity, ?string $bouwsoort): array
    {
        return match (self::tryFrom((string) $activity)) {
            self::Dakkapel => [false, true],
            self::Dakopbouw => [true, false],
            self::AanEnUitbouw => [$bouwsoort === 'hoofdgebouw', false],
            null => [false, false],
        };
    }
}
