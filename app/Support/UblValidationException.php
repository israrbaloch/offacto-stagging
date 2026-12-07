<?php

namespace App\Support;

use RuntimeException;

class UblValidationException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(private array $errors)
    {
        parent::__construct('UBL validation failed: '.implode(' ', $errors));
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
