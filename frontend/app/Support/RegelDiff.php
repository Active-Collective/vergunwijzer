<?php

namespace App\Support;

/** Regel-voor-regel verschil tussen twee teksten (kleine teksten: prompts), zonder extra pakket. */
final class RegelDiff
{
    /**
     * Van $oud naar $nieuw: 'weg' stond in $oud en niet meer in $nieuw, 'nieuw' is erbij gekomen.
     *
     * @return list<array{soort: 'gelijk'|'weg'|'nieuw', tekst: string}>
     */
    public static function maak(string $oud, string $nieuw): array
    {
        $a = explode("\n", $oud);
        $b = explode("\n", $nieuw);
        $n = count($a);
        $m = count($b);

        // langste gemeenschappelijke deelreeks, van achteren naar voren opgebouwd
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $uit = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $uit[] = ['soort' => 'gelijk', 'tekst' => $a[$i++]];
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $uit[] = ['soort' => 'weg', 'tekst' => $a[$i++]];
            } else {
                $uit[] = ['soort' => 'nieuw', 'tekst' => $b[$j++]];
            }
        }
        for (; $i < $n; $i++) {
            $uit[] = ['soort' => 'weg', 'tekst' => $a[$i]];
        }
        for (; $j < $m; $j++) {
            $uit[] = ['soort' => 'nieuw', 'tekst' => $b[$j]];
        }

        return $uit;
    }
}
