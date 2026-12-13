<?php

namespace App\Documents;

use App\Booking\Failure;
use App\Booking\OfficeBooking;
use App\Models\Plan;
use App\Models\PlanDocument;
use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Support\SuiteApps;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A newcomer's expiring documents, such as a hygiene passport, an occupational safety card, a work permit or a driving
 * licence, added to Document Expiry Tracker of JSP-IT Business Suite (SUITE_DOCUMENTS_URL) from the plan's page through
 * its document endpoints (integration contract 1): where a document can go (GET /api/suite/documents/targets), adding
 * it (POST /api/suite/documents) and how it is doing (GET /api/suite/documents?ids=).
 *
 * The calls are made as for Office Booking (App\Booking\OfficeBooking): from the server with the signed-in person's own
 * access token, 5 seconds at most, without following redirects; the answers are checked and shown as plain text. Only
 * the people who may change the plan add documents; the newcomer is the responsible person there when they have an
 * account, and the document's holder is the newcomer.
 *
 * Adding is idempotent: the form carries a random key, made when the form is shown and kept when it is sent again, and
 * the Idempotency-Key `employee-onboarding:plan:<plan>:document:<form key>` gives the document added the first time.
 * The status is asked when someone who may change the plan opens its page, at most once a minute for each document;
 * a document's status changes with time (valid, expiring, expired), so it is asked as long as it is on the plan.
 */
final class NewcomerDocuments
{
    public const OK = 'ok';

    public const TARGETS_PATH = '/api/suite/documents/targets';

    public const DOCUMENTS_PATH = '/api/suite/documents';

    /** The app that normally tracks documents; it names the feature before the app has answered. */
    public const DEFAULT_APP = 'document-expiry-tracker';

    /** The documents that newcomers often have, offered as names in the form (keys of documents.kinds). */
    public const KINDS = ['hygiene_passport', 'safety_card', 'work_permit', 'driving_licence'];

    /** Each document is asked about at most once in this many seconds. */
    public const STATUS_INTERVAL = 60;

    /** At most this many document ids in one status request, as the contract allows. */
    public const STATUS_BATCH = 50;

    /** At most this many documents of a plan are asked about when its page is opened. */
    public const MAX_REFRESH = 100;

    /** The longest title, identifier and holder the document endpoints take. */
    public const FIELD_MAX = 200;

    public const MAX_TARGETS = 100;

    /** The random key of the form: 20 lowercase letters and digits. */
    public const FORM_KEY = '/^[a-z0-9]{20}$/';

    private const ID = '/^[A-Za-z0-9_.:-]{1,80}$/';

    private const APP = '/^[a-z0-9-]{1,40}$/';

    public function __construct(private readonly SessionTokens $tokens) {}

    /** Whether the person may add documents of the plan: it is not archived and they may change it. */
    public static function allowed(User $user, Plan $plan): bool
    {
        return Settings::documentsEnabled() && Gate::forUser($user)->allows('update', $plan);
    }

    /** The name of the app that tracks documents, before it has answered. */
    public static function appName(): string
    {
        return SuiteApps::name(self::DEFAULT_APP);
    }

    /** A new random key for the form. */
    public static function newFormKey(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $key = '';
        for ($i = 0; $i < 20; $i++) {
            $key .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $key;
    }

    /** Asks Document Expiry Tracker where the person can add a document. */
    public function targets(Request $request): DocumentTargets
    {
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return new DocumentTargets(Failure::SIGN_IN, self::appName());
        }
        try {
            $response = OfficeBooking::request(Http::withOptions([]), $token, app()->getLocale())->get(Settings::documentsUrl().self::TARGETS_PATH);
        } catch (Throwable $e) {
            Log::warning('Document Expiry Tracker is not reachable.', ['error' => $e::class]);

            return new DocumentTargets(Failure::UNREACHABLE, self::appName());
        }
        if (! self::succeeded($response)) {
            return new DocumentTargets(Failure::fromResponse($response)->kind, self::appName());
        }
        $parsed = self::parseTargets($response->json());
        if ($parsed === null) {
            Log::warning('The document targets answer does not have the expected shape.');

            return new DocumentTargets(Failure::INVALID, self::appName());
        }

        return new DocumentTargets(self::OK, $parsed['name'], $parsed['targets']);
    }

    /**
     * Adds the document to Document Expiry Tracker and keeps it on the plan. Answers the state (`ok` or a kind of
     * App\Booking\Failure), the problems the app found in the details and, when added, the record.
     *
     * @param  array{target: string, title: string, identifier: string, expiry: string|null, key: string}  $input
     * @return array{state: string, document: PlanDocument|null, issues: list<string>}
     */
    public function add(Request $request, Plan $plan, array $input): array
    {
        $fail = fn (string $state, string ...$issues) => ['state' => $state, 'document' => null, 'issues' => array_values($issues)];
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return $fail(Failure::SIGN_IN);
        }
        $body = self::body($plan, $input);
        $key = self::idempotencyKey($plan, $input['key']);
        try {
            $response = OfficeBooking::request(Http::withOptions([]), $token, app()->getLocale())
                ->withHeaders(['Idempotency-Key' => $key])
                ->post(Settings::documentsUrl().self::DOCUMENTS_PATH, $body);
        } catch (Throwable $e) {
            Log::warning('Document Expiry Tracker is not reachable.', ['error' => $e::class]);

            return $fail(Failure::UNREACHABLE);
        }
        if (! self::succeeded($response)) {
            $failure = Failure::fromResponse($response);
            if ($failure->kind === Failure::UNREACHABLE) {
                Log::warning('Document Expiry Tracker answered the document.', ['status' => $response->status()]);
            }

            return $fail($failure->kind, ...($failure->kind === Failure::VALIDATION ? self::issues($response->json('issues')) : []));
        }
        $document = self::parseDocument($response->json());
        if ($document === null) {
            Log::warning('The document answer does not have the expected shape.');

            return $fail(Failure::INVALID);
        }

        /** @var User $user */
        $user = $request->user();

        return ['state' => self::OK, 'document' => $this->remember($plan, $document, $body['title'], $key, $user), 'issues' => []];
    }

    /**
     * Asks Document Expiry Tracker how the plan's documents are doing and keeps it, for a person who may change the
     * plan and has a single sign-on token: only documents that were not asked about in the last minute, 50 in a
     * request. A document the app no longer gives (deleted, or not visible to the person) keeps what was known. Never
     * fails for the other app.
     */
    public function refresh(Request $request, Plan $plan): void
    {
        $user = $request->user();
        if (! Settings::documentsEnabled() || ! $user instanceof User || ! SessionTokens::has($request) || ! Gate::forUser($user)->allows('update', $plan)) {
            return;
        }
        $rows = PlanDocument::query()->where('plan_id', $plan->id)->where('demo', false)
            ->where(fn ($q) => $q->whereNull('status_checked_at')->orWhere('status_checked_at', '<=', now()->subSeconds(self::STATUS_INTERVAL)))
            ->orderByDesc('added_at')->orderByDesc('id')->limit(self::MAX_REFRESH)->get()
            ->filter(fn (PlanDocument $row) => preg_match(self::ID, $row->document_id) === 1)->values();
        if ($rows->isEmpty()) {
            return;
        }
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return;
        }
        $locale = app()->getLocale();
        $url = Settings::documentsUrl();
        // Whatever the answers, each document waits a minute before it is asked about again.
        PlanDocument::query()->whereKey($rows->modelKeys())->update(['status_checked_at' => now()]);

        $batches = [];
        foreach ($rows->groupBy('app') as $app => $list) {
            foreach ($list->chunk(self::STATUS_BATCH) as $chunk) {
                $batches[] = ['app' => (string) $app, 'rows' => $chunk->values()];
            }
        }
        $responses = Http::pool(function (Pool $pool) use ($batches, $token, $locale, $url): array {
            $requests = [];
            foreach ($batches as $i => $batch) {
                $ids = $batch['rows']->pluck('document_id')->unique()->implode(',');
                $requests[] = OfficeBooking::request($pool->as('batch-'.$i), $token, $locale)->get($url.self::DOCUMENTS_PATH, ['ids' => $ids]);
            }

            return $requests;
        });

        foreach ($batches as $i => $batch) {
            $response = $responses['batch-'.$i] ?? null;
            if (! self::ok($response)) {
                continue;
            }
            $documents = self::parseDocuments($response->json(), $batch['app']);
            if ($documents === null) {
                Log::warning('The document status answer does not have the expected shape.', ['app' => $batch['app']]);

                continue;
            }
            foreach ($batch['rows'] as $row) {
                /** @var PlanDocument $row */
                $document = $documents[$row->document_id] ?? null;
                if ($document === null) {
                    continue;
                }
                $row->forceFill(['status' => $document['status'], 'expiry_on' => $document['expiry'], 'renewed_on' => $document['renewed']]);
                // The title and address as the app gives them now; one that does not fit keeps the earlier one.
                if ($document['title'] !== null) {
                    $row->title = $document['title'];
                }
                if ($document['url'] !== null) {
                    $row->url = $document['url'];
                }
                $row->save();
            }
        }
    }

    /**
     * Keeps the document on the plan. The same document again (a form sent twice) keeps the time and person of the
     * first time.
     *
     * @param  array{app: string, id: string, title: string|null, url: string|null, status: string|null, expiry: string|null, renewed: string|null}  $document
     */
    private function remember(Plan $plan, array $document, string $title, string $key, User $user): PlanDocument
    {
        $find = fn () => PlanDocument::query()->where('plan_id', $plan->id)
            ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere(fn ($q) => $q->where('app', $document['app'])->where('document_id', $document['id'])))
            ->first();
        $row = $find() ?? new PlanDocument;
        if (! $row->exists) {
            $row->forceFill(['plan_id' => $plan->id, 'idempotency_key' => $key, 'added_by_id' => $user->id, 'added_at' => now(), 'demo' => false]);
        }
        $row->forceFill([
            'app' => $document['app'], 'document_id' => $document['id'], 'title' => $document['title'] ?? $title, 'url' => $document['url'],
            'status' => $document['status'], 'expiry_on' => $document['expiry'], 'renewed_on' => $document['renewed'], 'status_checked_at' => now(),
        ]);
        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // The same form sent at the same time from another request: that one kept it.
            $row = $find() ?? $row;
        }

        return $row;
    }

    /**
     * The request body of POST /api/suite/documents: the newcomer is the holder, and the responsible person when they
     * have an account (Document Expiry Tracker gives it to the sender otherwise).
     *
     * @param  array{target: string, title: string, identifier: string, expiry: string|null, key: string}  $input
     * @return array{target: string, title: string, identifier: string, owner: string, expiryDate: string|null, responsible: string|null, source: array{app: string, title: string, url: string}}
     */
    public static function body(Plan $plan, array $input): array
    {
        $employee = $plan->employee;

        return [
            'target' => $input['target'],
            'title' => $input['title'],
            'identifier' => $input['identifier'],
            'owner' => self::clip($plan->employee_name, self::FIELD_MAX),
            'expiryDate' => $input['expiry'],
            'responsible' => $employee !== null && $employee->is_active && ! $employee->demo ? $employee->email : null,
            'source' => [
                'app' => self::sourceApp(),
                'title' => self::clip(__('workspace.source_title', ['name' => $plan->employee_name]), 200),
                'url' => Settings::baseUrl().route('plans.show', $plan, false),
            ],
        ];
    }

    /** `<app>:plan:<plan>:document:<form key>`, or with a hash of it when that is longer than 80 characters. */
    public static function idempotencyKey(Plan $plan, string $formKey): string
    {
        $key = self::sourceApp().':plan:'.$plan->id.':document:'.$formKey;

        return strlen($key) <= 80 ? $key : substr(self::sourceApp(), 0, 20).':document:'.substr(hash('sha256', $key), 0, 40);
    }

    /** This app's id for the other apps: the client id when it is a valid app id. */
    private static function sourceApp(): string
    {
        $id = Settings::clientId();

        return preg_match(self::APP, $id) === 1 ? $id : 'employee-onboarding';
    }

    /**
     * A targets answer, or null when its shape is wrong. Targets of a wrong shape are left out.
     *
     * @return array{app: string, name: string, targets: list<array{id: string, title: string, detail: string}>}|null
     */
    public static function parseTargets(mixed $json): ?array
    {
        if (! is_array($json) || ($json['contract'] ?? null) !== 1 || ! is_string($json['app'] ?? null) || preg_match(self::APP, $json['app']) !== 1
            || ! is_array($json['targets'] ?? null) || ! array_is_list($json['targets'])) {
            return null;
        }
        $targets = [];
        $seen = [];
        foreach (array_slice($json['targets'], 0, self::MAX_TARGETS) as $target) {
            if (! is_array($target) || ! is_string($target['id'] ?? null) || preg_match(self::ID, $target['id']) !== 1 || isset($seen[$target['id']])) {
                continue;
            }
            $title = self::text($target['title'] ?? null, 300);
            $detail = ($target['detail'] ?? null) === null ? '' : self::text($target['detail'], 500);
            if ($title === null || $title === '' || $detail === null) {
                continue;
            }
            $seen[$target['id']] = true;
            $targets[] = ['id' => $target['id'], 'title' => $title, 'detail' => $detail];
        }
        $name = self::text($json['name'] ?? null, 100);

        return ['app' => $json['app'], 'name' => $name !== null && $name !== '' ? $name : SuiteApps::name($json['app']), 'targets' => $targets];
    }

    /**
     * The document in an answer of POST, or null when its shape is wrong. A title that does not fit is left out, and an
     * address that is not http or https too; an unknown status or a date that is not a date is unknown.
     *
     * @return array{app: string, id: string, title: string|null, url: string|null, status: string|null, expiry: string|null, renewed: string|null}|null
     */
    public static function parseDocument(mixed $json): ?array
    {
        if (! is_array($json) || ($json['contract'] ?? null) !== 1 || ! is_string($json['app'] ?? null) || preg_match(self::APP, $json['app']) !== 1) {
            return null;
        }

        return self::document($json['document'] ?? null, $json['app']);
    }

    /**
     * A document status answer, by document id, or null when its shape is wrong. Documents of a wrong shape are left out.
     *
     * @return array<string, array{app: string, id: string, title: string|null, url: string|null, status: string|null, expiry: string|null, renewed: string|null}>|null
     */
    public static function parseDocuments(mixed $json, string $app): ?array
    {
        if (! is_array($json) || ($json['contract'] ?? null) !== 1 || ($json['app'] ?? null) !== $app || ! is_array($json['documents'] ?? null) || ! array_is_list($json['documents'])) {
            return null;
        }
        $documents = [];
        foreach (array_slice($json['documents'], 0, self::STATUS_BATCH) as $item) {
            $document = self::document($item, $app);
            if ($document !== null && ! isset($documents[$document['id']])) {
                $documents[$document['id']] = $document;
            }
        }

        return $documents;
    }

    /** @return array{app: string, id: string, title: string|null, url: string|null, status: string|null, expiry: string|null, renewed: string|null}|null */
    private static function document(mixed $document, string $app): ?array
    {
        if (! is_array($document)) {
            return null;
        }
        $id = OfficeBooking::id($document['id'] ?? null);
        if ($id === null) {
            return null;
        }
        $title = self::text($document['title'] ?? null, self::FIELD_MAX);
        $status = $document['status'] ?? null;

        return [
            'app' => $app,
            'id' => $id,
            'title' => $title !== null && $title !== '' ? $title : null,
            'url' => OfficeBooking::webAddress($document['url'] ?? null),
            'status' => in_array($status, PlanDocument::STATUSES, true) ? $status : null,
            'expiry' => self::date($document['expiryDate'] ?? null),
            'renewed' => self::date($document['renewedOn'] ?? null),
        ];
    }

    /** A YYYY-MM-DD date from 1900 to 2199, or null. */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || $value < '1900-01-01' || $value > '2199-12-31') {
            return null;
        }

        return $value;
    }

    /** Text of at most $max characters as plain text on one line, or null when it is not such text. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max) {
            return null;
        }

        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value));
    }

    /**
     * The messages of the problems Document Expiry Tracker found, as plain text: at most five.
     *
     * @return list<string>
     */
    private static function issues(mixed $issues): array
    {
        $messages = [];
        foreach (is_array($issues) && array_is_list($issues) ? array_slice($issues, 0, 20) : [] as $issue) {
            $message = is_array($issue) ? Failure::plain($issue['message'] ?? null, 300) : null;
            if ($message !== null && ! in_array($message, $messages, true)) {
                $messages[] = $message;
            }
        }

        return array_slice($messages, 0, 5);
    }

    /** @phpstan-assert-if-true Response $response */
    private static function ok(mixed $response): bool
    {
        return $response instanceof Response && self::succeeded($response);
    }

    private static function succeeded(Response $response): bool
    {
        return in_array($response->status(), [200, 201], true);
    }

    private static function clip(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
