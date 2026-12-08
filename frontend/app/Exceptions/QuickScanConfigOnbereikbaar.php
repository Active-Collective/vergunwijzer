<?php

namespace App\Exceptions;

use RuntimeException;

/** De config-API van de quickscan is niet ingesteld, niet bereikbaar of gaf een onverwacht antwoord. */
class QuickScanConfigOnbereikbaar extends RuntimeException
{
}
