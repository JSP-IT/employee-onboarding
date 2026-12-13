<?php

namespace App\Documents;

/**
 * Where a document can go in Document Expiry Tracker (GET /api/suite/documents/targets): its categories, or why it
 * could not be asked (`ok` or a kind of App\Booking\Failure).
 */
final readonly class DocumentTargets
{
    /** @param list<array{id: string, title: string, detail: string}> $targets */
    public function __construct(public string $state, public string $name, public array $targets = []) {}

    public function usable(): bool
    {
        return $this->state === NewcomerDocuments::OK && $this->targets !== [];
    }
}
