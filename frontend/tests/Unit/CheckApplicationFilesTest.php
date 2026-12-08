<?php

namespace Tests\Unit;

use App\Console\Commands\CheckApplicationFiles;
use App\Models\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CheckApplicationFilesTest extends TestCase
{
    public function test_it_uses_the_aanvragen_storage_path_for_application_details(): void
    {
        $command = new class extends CheckApplicationFiles
        {
            public function detailsFileFor(Application $application): string
            {
                return $this->detailsFile($application);
            }
        };

        $application = (new Application)->forceFill(['id' => 18376]);

        $this->assertSame(
            'aanvragen/application_details_18376.xml',
            $command->detailsFileFor($application)
        );
    }

    public function test_it_reserves_one_automatic_attempt_per_scheduler_window(): void
    {
        Cache::flush();
        $command = new class extends CheckApplicationFiles
        {
            public function reserveAttemptFor(string $type, Application $application): bool
            {
                return $this->reserveAttempt($type, $application);
            }
        };
        $application = (new Application)->forceFill(['id' => 18376]);

        $this->assertTrue($command->reserveAttemptFor('rule-data', $application));
        $this->assertFalse($command->reserveAttemptFor('rule-data', $application));
        $this->assertTrue($command->reserveAttemptFor('details', $application));
    }

    public function test_zero_byte_details_are_treated_as_missing(): void
    {
        Storage::fake('local');
        $command = new class extends CheckApplicationFiles
        {
            public function detailsFileIsUsableFor(string $path): bool
            {
                return $this->detailsFileIsUsable($path);
            }
        };

        Storage::disk('local')->put('aanvragen/empty.xml', '');
        Storage::disk('local')->put('aanvragen/valid.xml', '<xml />');

        $this->assertFalse($command->detailsFileIsUsableFor('aanvragen/missing.xml'));
        $this->assertFalse($command->detailsFileIsUsableFor('aanvragen/empty.xml'));
        $this->assertTrue($command->detailsFileIsUsableFor('aanvragen/valid.xml'));
    }
}
