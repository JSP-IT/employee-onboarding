<?php

namespace App\Newcomers;

/** What Staff Manager told of the new people: `ok`, or why it could not be asked (a kind of App\Booking\Failure). */
final readonly class NewcomerList
{
    public const OK = 'ok';

    /** @param list<Newcomer> $people */
    public function __construct(public string $state, public array $people = [], public bool $more = false) {}

    public function known(): bool
    {
        return $this->state === self::OK;
    }

    public function find(string $id): ?Newcomer
    {
        foreach ($this->people as $person) {
            if ($person->id === $id) {
                return $person;
            }
        }

        return null;
    }
}
