<?php

namespace App\Exceptions;

use RuntimeException;

/** Een instelling voldoet niet aan de regels (ontbrekende of onbekende placeholders, ongeldige JSON). */
class InstellingOngeldig extends RuntimeException
{
    /**
     * @param  list<string>  $ontbrekend
     * @param  list<string>  $onbekend
     */
    public function __construct(string $message, public readonly array $ontbrekend = [], public readonly array $onbekend = [])
    {
        parent::__construct($message);
    }
}
