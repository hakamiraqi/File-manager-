<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\License;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admin → Licence: enter or remove the Envato purchase code. */
class LicenseController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/License', ['license' => License::status()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['purchase_code' => ['required', 'string', 'max:64']]);
        $result = License::activate(trim($data['purchase_code']));

        return $result['ok']
            ? back()->with('success', __('The licence is activated on this site.'))
            : back()->withErrors(['purchase_code' => $result['message']]);
    }

    public function destroy(): RedirectResponse
    {
        $result = License::deactivate();

        return $result['ok']
            ? back()->with('success', __('The licence is removed from this site. You can now activate it on another site.'))
            : back()->withErrors(['purchase_code' => $result['message']]);
    }
}
