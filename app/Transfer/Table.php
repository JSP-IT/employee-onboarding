<?php

namespace App\Transfer;

/**
 * A table of the suite export: its key in the document's `data`, the database table and its columns (see Field). The
 * records keep their ids.
 */
final class Table
{
    /** @var array<string, Field> The columns other than the id, by column name. */
    public readonly array $fields;

    /**
     * @param  array<string, string>  $fields  The exported columns other than the id, with their specs.
     * @param  list<string>  $links  Columns that may hold the address of a suite app, which `urlRewrites` change.
     * @param  list<list<string>>  $unique  Sets of columns that are unique in the table.
     * @param  bool  $content  Whether the table holds the organisation's own content, which makes the app not empty.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $table,
        array $fields,
        public readonly array $links = [],
        public readonly array $unique = [],
        public readonly bool $content = true,
    ) {
        $parsed = [];
        foreach ($fields as $column => $spec) {
            $parsed[$column] = Field::parse($column, $spec);
        }
        $this->fields = $parsed;
    }
}
