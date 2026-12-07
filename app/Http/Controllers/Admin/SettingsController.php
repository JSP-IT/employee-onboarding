<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(): View
    {
        return view('admin.settings', ['settings' => Setting::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $settings = Setting::current();
        $settings->fill($request->validate([
            'organization_name' => ['nullable', 'string', 'max:200'],
            'due_soon_days' => ['required', 'integer', 'min:0', 'max:30'],
            'retention_months' => ['required', 'integer', 'min:0', 'max:120'],
        ]));
        // A name typed in here is real: removing the example data no longer clears it.
        if ($settings->isDirty('organization_name')) {
            $settings->demo = false;
        }
        $settings->save();

        return back()->with('status', __('admin.settings.saved'));
    }
}
