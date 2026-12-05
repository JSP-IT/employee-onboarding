<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Sqlite;

/**
 * Case-insensitive "contains" search that also works for non-ASCII letters (ä, ö, å). PostgreSQL's LOWER() handles
 * Unicode; SQLite's does not, so a Unicode-aware function is registered on SQLite connections.
 */
final class Search
{
    private const SQLITE_FUNCTION = 'unicode_lower';

    /** @var array<int, true> */
    private static array $registered = [];

    /** The LIKE pattern for a term: lower case, with %, _ and \ escaped. */
    public static function pattern(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($term))).'%';
    }

    /** SQL condition "column contains the pattern", for use with whereRaw. */
    public static function condition(string $column): string
    {
        return self::lowerFunction()."(COALESCE({$column}, '')) LIKE ? ESCAPE '\\'";
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>|QueryBuilder  $query
     * @param  list<string>  $columns
     */
    public static function orWhereContains(Builder|QueryBuilder $query, array $columns, string $term): void
    {
        $pattern = self::pattern($term);
        foreach ($columns as $column) {
            $query->orWhereRaw(self::condition($column), [$pattern]);
        }
    }

    private static function lowerFunction(): string
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return 'LOWER';
        }

        $pdo = $connection->getPdo();
        $id = spl_object_id($pdo);
        if (! isset(self::$registered[$id])) {
            $lower = fn ($value) => $value === null ? null : mb_strtolower((string) $value);
            if ($pdo instanceof Sqlite) {
                $pdo->createFunction(self::SQLITE_FUNCTION, $lower, 1, PDO::SQLITE_DETERMINISTIC);
            } else {
                $pdo->sqliteCreateFunction(self::SQLITE_FUNCTION, $lower, 1);
            }
            self::$registered[$id] = true;
        }

        return self::SQLITE_FUNCTION;
    }
}
