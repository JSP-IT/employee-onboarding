<?php

namespace App\Transfer;

use RuntimeException;

/** The app already has its own content, so it does not take an import. */
final class NotEmpty extends RuntimeException
{
    /** @param array<string, int> $blocking The number of own records of each kind. */
    public function __construct(public readonly array $blocking)
    {
        parent::__construct('not_empty');
    }
}
