<?php

namespace App\Transfer;

use App\Models\Setting;
use App\Models\User;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POST /api/suite/import: takes a suite export (see SuiteExport) into an application that has no content of its own,
 * all or nothing. The whole document is checked before anything is written; then, in one transaction, the example
 * data is removed (as DELETE /api/suite/demo does), the users are matched by email address or created, the settings
 * are replaced and the records are written with their exported ids. Nothing is sent: no email and no reminders, and
 * the imported reminder log keeps the reminders that were sent already from going out again.
 */
final class SuiteImport
{
    /** Rows per insert statement. */
    private const CHUNK = 500;

    public function __construct(private readonly SuiteData $data) {}

    /**
     * The number of the organisation's own records of each kind that make the application not empty: the example
     * data, the users and the settings do not count.
     *
     * @return array<string, int>
     */
    public function blocking(): array
    {
        $blocking = [];
        foreach (SuiteData::tables() as $table) {
            $count = $table->content ? DB::table($table->table)->where('demo', false)->count() : 0;
            if ($count > 0) {
                $blocking[$table->key] = $count;
            }
        }

        return $blocking;
    }

    /** The `exportId` of the last successful import, or null. */
    public function importedFrom(): ?string
    {
        $id = DB::table('settings')->where('id', 1)->value('suite_import_id');

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<mixed>  $body  The request: contract, exportId, document and urlRewrites.
     * @return array{imported: array<string, int>, users: array{matched: int, created: int}}
     *
     * @throws NotEmpty
     * @throws UnsupportedFormat
     * @throws InvalidDocument
     */
    public function import(array $body, User $caller): array
    {
        if (($blocking = $this->blocking()) !== []) {
            throw new NotEmpty($blocking);
        }
        $document = $this->read($body);

        try {
            return DB::transaction(fn () => $this->write($document, $caller));
        } catch (UniqueConstraintViolationException) {
            // Something was added at the same time.
            throw new NotEmpty($this->blocking());
        }
    }

    /**
     * Checks the whole request and gives the records to write, as database columns (user columns still hold refs).
     *
     * @param  array<mixed>  $body
     * @return array{exportId: string, users: list<array{ref: string, email: string, name: string, active: bool, prefs: array<string, mixed>}>, settings: array<string, mixed>, tables: array<string, list<array<string, mixed>>>}
     */
    private function read(array $body): array
    {
        if (array_key_exists('contract', $body) && $body['contract'] !== 1) {
            throw new UnsupportedFormat;
        }
        $document = $body['document'] ?? null;
        if (! self::isObject($document)) {
            throw new InvalidDocument('document must be an object');
        }
        $version = $document['formatVersion'] ?? null;
        if (($document['format'] ?? null) !== SuiteData::FORMAT || ! is_int($version) || $version < 1 || $version > SuiteData::FORMAT_VERSION) {
            throw new UnsupportedFormat;
        }
        $exportId = $body['exportId'] ?? null;
        if (! is_string($exportId) || trim($exportId) === '' || mb_strlen($exportId) > 100) {
            throw new InvalidDocument('exportId must be a string of 1 to 100 characters');
        }
        $rewrites = $this->rewrites($body['urlRewrites'] ?? []);
        $users = $this->users($document['users'] ?? null);
        $refs = array_flip(array_column($users, 'ref'));

        $data = $document['data'] ?? null;
        if (! self::isObject($data)) {
            throw new InvalidDocument('data must be an object');
        }
        $settings = $this->record(SuiteData::settings(), $data['settings'] ?? null, 'data.settings', $rewrites, $refs, false);

        $tables = [];
        $ids = [];
        foreach (SuiteData::tables() as $table) {
            $items = $data[$table->key] ?? [];
            if (! is_array($items) || ! array_is_list($items)) {
                throw new InvalidDocument('data.'.$table->key.' must be a list');
            }
            $rows = [];
            $ids[$table->key] = [];
            foreach ($items as $index => $item) {
                $row = $this->record($table, $item, 'data.'.$table->key.'['.$index.']', $rewrites, $refs, true);
                if (isset($ids[$table->key][$row['id']])) {
                    throw new InvalidDocument('data.'.$table->key.' has the id '.$row['id'].' twice');
                }
                $ids[$table->key][$row['id']] = true;
                $rows[] = $row;
            }
            $tables[$table->key] = $rows;
        }

        foreach (SuiteData::tables() as $table) {
            $this->checkReferences($table, $tables[$table->key], $ids);
            $this->checkUnique($table, $tables[$table->key]);
        }
        $problem = SuiteData::problems($tables);
        if ($problem !== null) {
            throw new InvalidDocument($problem);
        }

        return ['exportId' => $exportId, 'users' => $users, 'settings' => $settings, 'tables' => $tables];
    }

    /**
     * A record of the document as database columns, or the InvalidDocument that says what is wrong with it.
     *
     * @param  list<array{from: string, to: string}>  $rewrites
     * @param  array<string, int>  $refs
     * @return array<string, mixed>
     */
    private function record(Table $table, mixed $item, string $where, array $rewrites, array $refs, bool $withId): array
    {
        if (! self::isObject($item)) {
            throw new InvalidDocument($where.' must be an object');
        }
        $row = [];
        if ($withId) {
            $id = $item['id'] ?? null;
            if (! is_int($id) || $id < 1) {
                throw new InvalidDocument($where.'.id must be a positive whole number');
            }
            $row['id'] = $id;
        }
        foreach ($table->fields as $field) {
            $value = $item[$field->key] ?? null;
            if (is_string($value) && in_array($field->column, $table->links, true)) {
                $value = self::rewrite($value, $rewrites);
            }
            $problem = $field->problem($value);
            if ($problem === null && $field->type === 'user' && $value !== null && ! isset($refs[$value])) {
                $problem = 'refers to a user who is not in users';
            }
            if ($problem !== null) {
                throw new InvalidDocument($where.'.'.$field->key.' '.$problem);
            }
            $row[$field->column] = $field->import($value);
        }
        $problem = SuiteData::problem($table->key, $row);
        if ($problem !== null) {
            throw new InvalidDocument($where.': '.$problem);
        }

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array<int, true>>  $ids
     */
    private function checkReferences(Table $table, array $rows, array $ids): void
    {
        foreach ($table->fields as $field) {
            $target = $field->target();
            if ($target === null) {
                continue;
            }
            foreach ($rows as $row) {
                $id = $row[$field->column];
                if ($id !== null && ! isset($ids[$target][$id])) {
                    throw new InvalidDocument('data.'.$table->key.' id '.$row['id'].': '.$field->key.' '.$id.' is not in data.'.$target);
                }
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function checkUnique(Table $table, array $rows): void
    {
        foreach ($table->unique as $columns) {
            $seen = [];
            foreach ($rows as $row) {
                $values = array_map(fn (string $column) => $row[$column], $columns);
                if (in_array(null, $values, true)) {
                    continue;
                }
                $key = json_encode($values);
                if (isset($seen[$key])) {
                    throw new InvalidDocument('data.'.$table->key.' id '.$row['id'].': the same '.implode(', ', array_map(fn (string $c) => $table->fields[$c]->key, $columns)).' as id '.$seen[$key]);
                }
                $seen[$key] = $row['id'];
            }
        }
    }

    /**
     * @return list<array{ref: string, email: string, name: string, active: bool, prefs: array<string, mixed>}>
     */
    private function users(mixed $items): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidDocument('users must be a list');
        }
        $prefs = [];
        foreach (SuiteData::prefs() as $column => $spec) {
            $prefs[] = Field::parse($column, $spec);
        }
        $users = [];
        $refs = [];
        $emails = [];
        $validator = new EmailValidator;
        foreach ($items as $index => $item) {
            $where = 'users['.$index.']';
            if (! self::isObject($item)) {
                throw new InvalidDocument($where.' must be an object');
            }
            $ref = $item['ref'] ?? null;
            $email = $item['email'] ?? null;
            $name = $item['name'] ?? null;
            $active = $item['active'] ?? null;
            $own = $item['prefs'] ?? [];
            $problem = match (true) {
                ! is_string($ref) || trim($ref) === '' || mb_strlen($ref) > 100 => 'ref must be a string of 1 to 100 characters',
                isset($refs[$ref]) => 'ref is used twice',
                ! is_string($email) || mb_strlen($email) > 255 || ! $validator->isValid($email, new RFCValidation) => 'email must be an email address',
                isset($emails[Str::lower($email)]) => 'email is used twice',
                ! is_string($name) || trim($name) === '' || mb_strlen($name) > 255 => 'name must be a string of 1 to 255 characters',
                ! is_bool($active) => 'active must be true or false',
                ! self::isObject($own) => 'prefs must be an object',
                default => null,
            };
            if ($problem !== null) {
                throw new InvalidDocument($where.'.'.$problem);
            }
            /** @var string $ref */
            /** @var string $email */
            /** @var string $name */
            /** @var array<string, mixed> $own */
            $values = [];
            foreach ($prefs as $field) {
                if (! array_key_exists($field->key, $own)) {
                    continue;
                }
                $problem = $field->problem($own[$field->key]);
                if ($problem !== null) {
                    throw new InvalidDocument($where.'.prefs.'.$field->key.' '.$problem);
                }
                $values[$field->column] = $field->import($own[$field->key]);
            }
            $refs[$ref] = true;
            $emails[Str::lower($email)] = true;
            $users[] = ['ref' => $ref, 'email' => Str::lower($email), 'name' => $name, 'active' => (bool) $active, 'prefs' => $values];
        }

        return $users;
    }

    /** @return list<array{from: string, to: string}> The rewrites, the longest `from` first. */
    private function rewrites(mixed $items): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidDocument('urlRewrites must be a list');
        }
        $rewrites = [];
        foreach ($items as $index => $item) {
            $from = is_array($item) ? ($item['from'] ?? null) : null;
            $to = is_array($item) ? ($item['to'] ?? null) : null;
            if (! is_string($from) || ! is_string($to) || ! Str::isUrl($from, ['http', 'https']) || ! Str::isUrl($to, ['http', 'https'])) {
                throw new InvalidDocument('urlRewrites['.$index.'] must have an http or https address in from and to');
            }
            $rewrites[] = ['from' => $from, 'to' => $to];
        }
        usort($rewrites, fn (array $a, array $b) => strlen($b['from']) <=> strlen($a['from']));

        return $rewrites;
    }

    /**
     * The address with its leading `from` replaced with `to`, for the first (longest) `from` it starts with. The `from`
     * must end there or be followed by `/`, `?` or `#`, so that `https://a.example` does not match `https://a.example.org`.
     *
     * @param  list<array{from: string, to: string}>  $rewrites
     */
    public static function rewrite(string $value, array $rewrites): string
    {
        foreach ($rewrites as ['from' => $from, 'to' => $to]) {
            $from = rtrim($from, '/');
            $rest = substr($value, strlen($from));
            if (str_starts_with($value, $from) && ($rest === '' || in_array($rest[0], ['/', '?', '#'], true))) {
                return rtrim($to, '/').$rest;
            }
        }

        return $value;
    }

    /**
     * @param  array{exportId: string, users: list<array{ref: string, email: string, name: string, active: bool, prefs: array<string, mixed>}>, settings: array<string, mixed>, tables: array<string, list<array<string, mixed>>>}  $document
     * @return array{imported: array<string, int>, users: array{matched: int, created: int}}
     */
    private function write(array $document, User $caller): array
    {
        $this->data->removeDemo($caller);
        if (($blocking = $this->blocking()) !== []) {
            throw new NotEmpty($blocking);
        }

        $ids = [];
        $matched = 0;
        foreach ($document['users'] as $user) {
            $local = User::query()->whereRaw('lower(email) = ?', [$user['email']])->first();
            if ($local !== null) {
                $matched++;
            } else {
                // Linked at the person's first single sign-on, which also gives the role.
                $local = new User;
                $local->forceFill([
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'password' => null,
                    'oidc_subject' => null,
                    'role' => SuiteData::newUserRole(),
                    'is_active' => $user['active'],
                    ...$user['prefs'],
                ])->save();
            }
            $ids[$user['ref']] = $local->id;
        }

        Setting::current();
        DB::table('settings')->where('id', 1)->update([...$document['settings'], 'demo' => false, 'updated_at' => now()]);

        $imported = [];
        foreach (SuiteData::tables() as $table) {
            $users = array_filter($table->fields, fn (Field $field) => $field->type === 'user');
            $rows = $document['tables'][$table->key];
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table($table->table)->insert(array_map(function (array $row) use ($users, $ids) {
                    foreach ($users as $field) {
                        $row[$field->column] = $row[$field->column] === null ? null : $ids[$row[$field->column]];
                    }

                    return $row + ['demo' => false];
                }, $chunk));
            }
            $imported[$table->key] = count($rows);
        }
        SuiteData::imported();
        $this->advanceSequences();
        DB::table('settings')->where('id', 1)->update(['suite_import_id' => $document['exportId'], 'suite_imported_at' => now()]);

        return ['imported' => $imported, 'users' => ['matched' => $matched, 'created' => count($ids) - $matched]];
    }

    /** New records get ids after the imported ones. SQLite's autoincrement follows explicit ids by itself. */
    private function advanceSequences(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (SuiteData::tables() as $table) {
            DB::select("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from ".$table->table.'), 0) + 1, false)', [$table->table]);
        }
    }

    /** A JSON object: an array with keys (an empty one decodes as an empty array). */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
