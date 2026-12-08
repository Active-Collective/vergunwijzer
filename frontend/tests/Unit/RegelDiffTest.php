<?php

namespace Tests\Unit;

use App\Support\RegelDiff;
use PHPUnit\Framework\TestCase;

class RegelDiffTest extends TestCase
{
    public function test_it_marks_removed_new_and_unchanged_lines(): void
    {
        $diff = RegelDiff::maak("a\nb\nc", "a\nc\nd");

        $this->assertSame([
            ['soort' => 'gelijk', 'tekst' => 'a'],
            ['soort' => 'weg', 'tekst' => 'b'],
            ['soort' => 'gelijk', 'tekst' => 'c'],
            ['soort' => 'nieuw', 'tekst' => 'd'],
        ], $diff);
    }

    public function test_equal_texts_have_no_changes(): void
    {
        $this->assertSame([], array_filter(RegelDiff::maak("x\ny", "x\ny"), fn ($r) => $r['soort'] !== 'gelijk'));
    }
}
