<?php

namespace Tests\Feature;

use Tests\TestCase;

class PointLocationMapTest extends TestCase
{
    public function test_point_location_is_rendered_as_a_map_marker(): void
    {
        $view = $this->view('components.map', [
            'coordinates' => ['lat' => 52.4, 'lng' => 4.6],
            'coordinatesType' => 'Point',
            'isMonument' => false,
            'buildPlanes' => [],
        ]);

        $view->assertSee("coordinatesType === 'Point'", false);
        $view->assertSee('L.circleMarker(', false);
        $view->assertSee('{"lat":52.4,"lng":4.6}', false);
    }
}
