<?php

namespace App\Http\Controllers\Api;

use App\Demo\SuiteDemo;
use App\Transfer\InvalidDocument;
use App\Transfer\NotEmpty;
use App\Transfer\SuiteData;
use App\Transfer\SuiteExport;
use App\Transfer\SuiteImport;
use App\Transfer\UnsupportedFormat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;

/**
 * /api/suite/export and /api/suite/import: moving the organisation's data from one JSP-IT Business Suite installation
 * to another (integration contract 1). GET /api/suite/export gives everything as one document (see SuiteExport); GET
 * /api/suite/import tells whether the application can take an import, and POST /api/suite/import takes a document into
 * an application without content of its own (see SuiteImport). Administrators only, with the same bearer tokens and
 * errors as the other suite endpoints.
 */
class SuiteTransferController extends SuiteController
{
    /** An organisation's data is usually a few megabytes; a document of 50 MB or more must work too. */
    private const MEMORY = '2048M';

    public function export(Request $request, SuiteExport $export): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        self::raiseLimits();

        return response()->json($export->document(), 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('Cache-Control', 'no-store');
    }

    public function status(Request $request, SuiteImport $import): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $blocking = $import->blocking();

        return $this->answer([
            'empty' => $blocking === [],
            'blocking' => (object) $blocking,
            'demo' => SuiteDemo::count() > 0,
            'accepts' => [['format' => SuiteData::FORMAT, 'formatVersions' => range(1, SuiteData::FORMAT_VERSION)]],
            'importedFrom' => $import->importedFrom(),
        ]);
    }

    public function import(Request $request, SuiteImport $import): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        self::raiseLimits();

        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->refuse(400, ['error' => 'invalid_document', 'detail' => 'the body is not valid JSON']);
        }
        if (! is_array($body)) {
            return $this->refuse(400, ['error' => 'invalid_document', 'detail' => 'the body must be an object']);
        }

        try {
            $result = $import->import($body, $user);
        } catch (NotEmpty $e) {
            return $this->refuse(409, ['error' => 'not_empty', 'blocking' => (object) $e->blocking]);
        } catch (UnsupportedFormat) {
            return $this->refuse(400, ['error' => 'unsupported_format']);
        } catch (InvalidDocument $e) {
            return $this->refuse(400, ['error' => 'invalid_document', 'detail' => $e->getMessage()]);
        }

        return $this->answer(['imported' => (object) $result['imported'], 'users' => $result['users']]);
    }

    /** @param array<string, mixed> $body */
    private function refuse(int $status, array $body): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }

    private static function raiseLimits(): void
    {
        if (self::bytes((string) ini_get('memory_limit')) < self::bytes(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY);
        }
        set_time_limit(600);
    }

    /** A php.ini size such as 256M in bytes; -1 (no limit) is the largest. */
    private static function bytes(string $size): int
    {
        $size = trim($size);
        if ($size === '-1') {
            return PHP_INT_MAX;
        }
        $number = (int) $size;

        return match (strtoupper(substr($size, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
