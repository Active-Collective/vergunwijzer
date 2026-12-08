<?php

namespace Tests\Unit;

use App\Support\Geometry\DouglasPeucker;
use Tests\TestCase;

class ZoningGeometrySimplificationTest extends TestCase
{
    public function test_dense_collinear_points_are_reduced(): void
    {
        $ring = [];
        for ($i = 0; $i <= 100; $i++) {
            $ring[] = [4.0 + $i * 0.0001, 52.0];
        }
        $ring[] = [4.0, 52.0];

        $simplified = DouglasPeucker::simplify([$ring]);

        $this->assertLessThan(count($ring), count($simplified[0]));
        $this->assertSame($ring[0], $simplified[0][0]);
    }

    public function test_a_real_bend_is_preserved(): void
    {
        $ring = [
            [4.0, 52.0],
            [4.1, 52.0],
            [4.1, 52.1],
            [4.0, 52.1],
            [4.0, 52.0],
        ];

        $simplified = DouglasPeucker::simplify([$ring]);

        $this->assertContains([4.1, 52.1], $simplified[0]);
    }

    public function test_small_rings_are_left_untouched(): void
    {
        $ring = [[4.0, 52.0], [4.1, 52.0], [4.0, 52.1], [4.0, 52.0]];

        $simplified = DouglasPeucker::simplify([$ring]);

        $this->assertSame([$ring], $simplified);
    }

    public function test_multipolygon_nesting_is_handled(): void
    {
        $ring = [];
        for ($i = 0; $i <= 50; $i++) {
            $ring[] = [4.0 + $i * 0.0001, 52.0];
        }
        $ring[] = [4.0, 52.0];

        $multiPolygon = [[$ring]];

        $simplified = DouglasPeucker::simplify($multiPolygon);

        $this->assertLessThan(count($ring), count($simplified[0][0]));
    }
}
