<?php

namespace Tests\Feature;

use App\Models\ApplicationCategory;
use Database\Seeders\ApplicationCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationCategorySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_twice_does_not_duplicate_the_categories(): void
    {
        $this->seed(ApplicationCategorySeeder::class);
        $this->seed(ApplicationCategorySeeder::class);

        $this->assertSame(['Indicatieverzoek', 'Vergunningsaanvraag'], ApplicationCategory::query()->orderBy('name')->pluck('name')->all());
    }
}
