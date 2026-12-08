<?php

namespace App\Console\Commands;

use App\Models\ResultDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MoveDocumentsToPrivateDisk extends Command
{
    protected $signature = 'documents:move-to-private {--dry-run : Alleen tonen wat er verplaatst wordt}';

    protected $description = 'Verplaatst gegenereerde brieven van de public-disk naar de privé-disk (eenmalig, veilig om te herhalen)';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk(ResultDocument::DISK);
        $moved = $skipped = 0;

        foreach ($public->allFiles('documents') as $path) {
            // Bestaat het al op de privé-disk, dan is het eerder verplaatst; de publieke kopie gaat weg.
            if ($private->exists($path)) {
                $skipped++;
            } else {
                if ($this->option('dry-run')) {
                    $this->line("Zou verplaatsen: {$path}");
                    $moved++;

                    continue;
                }
                $private->writeStream($path, $public->readStream($path));
                $moved++;
            }

            if (! $this->option('dry-run')) {
                $public->delete($path);
            }
        }

        $this->info(($this->option('dry-run') ? 'Te verplaatsen' : 'Verplaatst').": {$moved}, al aanwezig: {$skipped}");

        return self::SUCCESS;
    }
}
