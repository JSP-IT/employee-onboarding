<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Suite\SuiteLanguage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LocaleController extends Controller
{
    public function __invoke(Request $request, SuiteLanguage $suite, string $locale): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            SuiteLanguage::take($request, $user, $locale);
            $suite->tell($request, $locale);
        } else {
            $request->session()->put('locale', $locale);
        }

        return redirect()->back(fallback: route('dashboard'));
    }
}
