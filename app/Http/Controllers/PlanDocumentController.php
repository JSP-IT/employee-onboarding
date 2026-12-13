<?php

namespace App\Http\Controllers;

use App\Booking\Failure;
use App\Documents\NewcomerDocuments;
use App\Models\Plan;
use App\Models\PlanDocument;
use App\Models\User;
use App\Oidc\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Adding a newcomer's expiring document to Document Expiry Tracker from the plan's page (see
 * App\Documents\NewcomerDocuments), and taking one off the plan. Only with single sign-on and SUITE_DOCUMENTS_URL, for
 * the people who may change the plan. Taking a document off the plan leaves it in Document Expiry Tracker.
 */
class PlanDocumentController extends Controller
{
    public function store(Request $request, Plan $plan, NewcomerDocuments $documents): RedirectResponse
    {
        abort_unless(Settings::documentsEnabled(), 404);
        $user = $request->user();
        abort_unless($user instanceof User && NewcomerDocuments::allowed($user, $plan), 403);

        $back = route('plans.show', ['plan' => $plan, 'document' => 'add']).'#add-document';
        $validator = Validator::make($request->all(), [
            'target' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,80}$/'],
            'title' => ['required', 'string', 'max:'.NewcomerDocuments::FIELD_MAX],
            'identifier' => ['nullable', 'string', 'max:'.NewcomerDocuments::FIELD_MAX],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2199-12-31'],
            'key' => ['required', 'string', 'regex:'.NewcomerDocuments::FORM_KEY],
        ], [], array_map(fn (mixed $label) => mb_strtolower((string) $label), [
            'target' => __('documents.form.category'),
            'title' => __('documents.form.name'),
            'identifier' => __('documents.form.identifier'),
            'expiry_date' => __('documents.form.expiry'),
            'key' => __('documents.form.form'),
        ]));
        if ($validator->fails()) {
            return redirect()->to($back)->withErrors($validator)->withInput($request->except('key'));
        }
        $data = $validator->validated();

        $result = $documents->add($request, $plan, [
            'target' => $data['target'],
            'title' => trim($data['title']),
            'identifier' => trim((string) ($data['identifier'] ?? '')),
            'expiry' => $data['expiry_date'] ?? null,
            'key' => $data['key'],
        ]);
        $document = $result['document'];
        if ($result['state'] !== NewcomerDocuments::OK || $document === null) {
            // A key used for other details is not sent again: the form gets a new one.
            $input = $result['state'] === Failure::KEY_REUSED ? $request->except('key') : $request->all();

            return redirect()->to($back)->withInput($input)->with('document_failure', ['state' => $result['state'], 'issues' => $result['issues']]);
        }

        return redirect()->to(route('plans.show', $plan).'#documents')
            ->with('status', __('documents.added', ['app' => $document->appName(), 'title' => $document->title]));
    }

    public function destroy(PlanDocument $document): RedirectResponse
    {
        Gate::authorize('update', $document->plan);
        $document->delete();

        return redirect()->to(route('plans.show', $document->plan).'#documents')
            ->with('status', __('documents.removed', ['app' => $document->appName()]));
    }
}
