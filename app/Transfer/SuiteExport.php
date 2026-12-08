<?php

namespace App\Transfer;

use App\Models\Setting;
use App\Oidc\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * GET /api/suite/export: everything the organisation keeps in the application, as one document that the JSP-IT Business
 * Suite imports into another installation (see SuiteImport). The tables and their columns are described in SuiteData.
 *
 * Left out: the example data (rows marked `demo`), sessions, passwords, single sign-on subjects and the application's
 * own bookkeeping. A record that refers to example data loses the reference, as when the example data is removed, and
 * a record that belongs to example data is left out with it. Records keep their ids; users are referred to by a `ref`
 * and listed once in `users`. The same data gives the same document, apart from `exportedAt`.
 */
final class SuiteExport
{
    /** @return array<string, mixed> */
    public function document(): array
    {
        $refs = [];
        $users = [];
        $prefs = array_map(fn (string $spec, string $column) => Field::parse($column, $spec), SuiteData::prefs(), array_keys(SuiteData::prefs()));
        foreach (DB::table('users')->where('demo', false)->lazyById() as $user) {
            $user = (array) $user;
            $ref = 'u'.$user['id'];
            $refs[(int) $user['id']] = $ref;
            $own = [];
            foreach ($prefs as $field) {
                $own[$field->key] = $field->export($user[$field->column]);
            }
            $users[] = ['ref' => $ref, 'email' => Str::lower($user['email']), 'name' => $user['name'], 'active' => (bool) $user['is_active'], 'prefs' => (object) $own];
        }

        Setting::current();
        $settings = (array) DB::table('settings')->where('id', 1)->first();
        $data = ['settings' => (object) $this->record(SuiteData::settings(), SuiteData::tidy('settings', $settings, $settings), $refs)];
        $kept = [];
        $counts = [];
        foreach (SuiteData::tables() as $table) {
            $records = [];
            $kept[$table->key] = [];
            foreach (DB::table($table->table)->where('demo', false)->lazyById() as $row) {
                $original = (array) $row;
                $row = $this->clear($table, $original, $refs, $kept);
                if ($row !== null) {
                    $records[] = ['id' => (int) $row['id'], ...$this->record($table, SuiteData::tidy($table->key, $row, $original), $refs)];
                    $kept[$table->key][(int) $row['id']] = true;
                }
            }
            $data[$table->key] = $records;
            $counts[$table->key] = count($records);
        }

        return [
            'contract' => 1,
            'app' => Settings::clientId(),
            'format' => SuiteData::FORMAT,
            'formatVersion' => SuiteData::FORMAT_VERSION,
            'appVersion' => self::version(),
            'exportedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'users' => $users,
            'data' => $data,
            'counts' => $counts === [] ? new stdClass : $counts,
        ];
    }

    /** The application's version, from the VERSION file. */
    public static function version(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : 'unknown';
    }

    /**
     * The row without its references to example data (or to anything else that is not exported): such a user or
     * optional reference becomes null, and a row that cannot be without it (it belongs to example data) is left out.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $refs
     * @param  array<string, array<int, true>>  $kept
     * @return array<string, mixed>|null
     */
    private function clear(Table $table, array $row, array $refs, array $kept): ?array
    {
        foreach ($table->fields as $field) {
            $value = $row[$field->column];
            $target = $field->target();
            $gone = $value !== null && (($field->type === 'user' && ! isset($refs[(int) $value])) || ($target !== null && ! isset($kept[$target][(int) $value])));
            if ($gone) {
                if (! $field->nullable) {
                    return null;
                }
                $row[$field->column] = null;
            }
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $refs
     * @return array<string, mixed>
     */
    private function record(Table $table, array $row, array $refs): array
    {
        $record = [];
        foreach ($table->fields as $field) {
            $value = $row[$field->column];
            $record[$field->key] = $field->type === 'user' ? ($value === null ? null : $refs[(int) $value] ?? null) : $field->export($value);
        }

        return $record;
    }
}
