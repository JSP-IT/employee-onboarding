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
        Setting::current()->update($request->validate([
            'organization_name' => ['nullable', 'string', 'max:200'],
            'due_soon_days' => ['required', 'integer', 'min:0', 'max:30'],
            'retention_months' => ['required', 'integer', 'min:0', 'max:120'],
        ]));

        return back()->with('status', __('admin.settings.saved'));
    }
}
