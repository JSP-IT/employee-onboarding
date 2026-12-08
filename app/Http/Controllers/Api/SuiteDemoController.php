<?php

namespace App\Http\Controllers\Api;

use App\Demo\SuiteDemo;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/suite/demo: the example data of JSP-IT Business Suite (see SuiteDemo). GET tells whether it is there, for every
 * role; POST adds a fresh set (replacing an earlier one) in the language of Accept-Language with dates relative to
 * today in `tz`, and DELETE removes it, both for administrators only.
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

    private function administrator(Request $request): User|JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof User && ! $user->isAdmin()) {
            return $this->error(403, 'no access');
        }

        return $user;
    }

    private function status(): JsonResponse
    {
        $items = SuiteDemo::count();

        return $this->answer(['demo' => ['present' => $items > 0, 'items' => $items]]);
    }
}
