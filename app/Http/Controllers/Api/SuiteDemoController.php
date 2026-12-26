<?php

namespace App\Http\Controllers\Api;

use App\Demo\SuiteDemo;
use App\Demo\SuiteDemoLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/suite/demo: the example data of JSP-IT Business Suite (see SuiteDemo). GET tells whether it is there, for every
 * role; POST adds a fresh set (replacing an earlier one) in the language of Accept-Language with dates relative to
 * today in `tz`, and DELETE removes it, both for administrators only. PUT /api/suite/demo/links links the example
 * records to those of other apps, and every answer has the page of the plan that another app refers to (SuiteDemoLinks).
 */
class SuiteDemoController extends SuiteController
{
    public function show(Request $request): JsonResponse
    {
        $user = $this->person($request);

        return $user instanceof JsonResponse ? $user : $this->status();
    }

    public function store(Request $request, SuiteDemo $demo): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $zone = $this->zone($request);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }
        $demo->add($user, $this->locale($request), $zone);

        return $this->status();
    }

    public function destroy(Request $request, SuiteDemo $demo): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $demo->remove($user);

        return $this->status();
    }

    /** PUT /api/suite/demo/links: the pages of other apps' example records, for the example records here. */
    public function links(Request $request): JsonResponse
    {
        $user = $this->administrator($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $links = SuiteDemoLinks::parse($request->getContent());
        if ($links === null) {
            return $this->error(400, 'invalid links');
        }
        SuiteDemoLinks::set($links);

        return $this->status();
    }

    private function status(): JsonResponse
    {
        $items = SuiteDemo::count();

        $records = SuiteDemoLinks::records();

        return $this->answer(['demo' => ['present' => $items > 0, 'items' => $items] + ($records === [] ? [] : ['records' => $records])]);
    }
}
