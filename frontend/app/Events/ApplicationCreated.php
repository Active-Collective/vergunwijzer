<?php

namespace App\Events;

use App\Models\Application;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ApplicationCreated
{
    use Dispatchable, SerializesModels;

    /**
     * De application instance.
     *
     * @var Application
     */
    public $application;

    /**
     * Maak een nieuw event instantie.
     *
     * @return void
     */
    public function __construct(Application $application)
    {
        $this->application = $application;
    }
}
