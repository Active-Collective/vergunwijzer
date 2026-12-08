<?php

namespace App\Support;

/**
 * Artikel 2.29 van het Besluit bouwwerken leefomgeving (vergunningvrije omgevingsplanactiviteiten) en het artikel
 * "Uitzonderingen op de vergunningplicht" uit het omgevingsplan van de gemeente (hier 22.27), uit de DSO-teksten die
 * bij de regeldata horen. Quick-scan toetst ze per eis.
 */
final class VergunningVrij
{
    /** @return array{bbl: ?string, omgevingsplan: ?string} */
    public static function teksten(array $regeldata): array
    {
        $teksten = array_filter((array) ($regeldata['regelteksten_results'] ?? []), 'is_string');

        return [
            'bbl' => self::artikel($teksten, '2.29', '\(vergunningvrije'),
            'omgevingsplan' => self::artikel($teksten, '22.27', 'Uitzonderingen'),
        ];
    }

    /** De tekst vanaf "Artikel {nummer} {kop}" tot het volgende artikel. */
    private static function artikel(array $teksten, string $nummer, string $kop): ?string
    {
        foreach ($teksten as $tekst) {
            if (! preg_match('/Artikel\s+'.preg_quote($nummer, '/').'\s+'.$kop.'/u', $tekst, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $begin = $m[0][1];
            $na = substr($tekst, $begin + strlen($m[0][0]));
            $einde = preg_match('/\n\s*Artikel\s+\d+(?:\.\d+)*\b/u', $na, $volgende, PREG_OFFSET_CAPTURE) ? $volgende[0][1] : 8000;

            return trim(substr($tekst, $begin, strlen($m[0][0]) + $einde));
        }

        return null;
    }
}
