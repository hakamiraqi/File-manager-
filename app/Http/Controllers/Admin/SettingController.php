<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    private const DEFAULTS = [
        'site_name' => 'Masmari',
        'logo_path' => null,
        'header_image_path' => null,
        'registration_enabled' => '1',
        'registration_role' => 'user',
        'default_locale' => 'ar',
        'active_skin' => 'clay',
        'custom_css' => '',
        'default_quota_mb' => '5120',
        'max_upload_mb' => '2048',
        'extension_filter_mode' => 'reject',
        'extension_list' => '',
        'max_zip_files' => '2000',
        'enable_pretty_links' => '0',
        'global_search' => '1',
        'content_indexing_enabled' => '1',
        'content_indexing_max_mb' => '25',
        'thumbnails_enabled' => '1',
        'thumbnail_max_px' => '400',
        'video_transcoding_enabled' => '1',
        'video_quality_targets' => '360,480,720',
        'interactive_video_enabled' => '0',
        'institution_university' => '',
        'institution_college' => '',
        'thesis_departments' => '',
        'thesis_subjects' => '',
        'oai_enabled' => '1',
        'work_day_start' => '08:00',
        'ai_model' => \App\Services\Ai\AiClient::DEFAULT_MODEL,
    ];

    public function index(): Response
    {
        $settings = array_merge(self::DEFAULTS, Setting::all_settings());
        // The AI key never goes back to the browser: only whether one is saved.
        $settings['ai_api_key_set'] = filled($settings['ai_api_key'] ?? null);
        unset($settings['ai_api_key'], $settings['license_code']);

        return Inertia::render('Admin/Settings', [
            'settings' => $settings,
            'skins' => config('filenest.skins'),
            'locales' => \App\Support\Locales::active(),
            'roles' => \App\Models\User::ROLES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'site_name' => ['required', 'string', 'max:100'],
            'registration_enabled' => ['boolean'],
            'registration_role' => ['required', 'in:user,editor,contributor'],
            'default_locale' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Support\Locales::active()))],
            'active_skin' => ['required', 'string', 'in:'.implode(',', config('filenest.skins')).',custom'],
            'custom_css' => ['nullable', 'string', 'max:20000'],
            'default_quota_mb' => ['required', 'integer', 'min:1'],
            'max_upload_mb' => ['required', 'integer', 'min:1'],
            'extension_filter_mode' => ['required', 'in:reject,allow'],
            'extension_list' => ['nullable', 'string', 'max:2000'],
            'max_zip_files' => ['required', 'integer', 'min:1'],
            'enable_pretty_links' => ['boolean'],
            'global_search' => ['boolean'],
            'content_indexing_enabled' => ['boolean'],
            'content_indexing_max_mb' => ['required', 'integer', 'min:1', 'max:500'],
            'thumbnails_enabled' => ['boolean'],
            'thumbnail_max_px' => ['required', 'integer', 'min:50', 'max:2000'],
            'video_transcoding_enabled' => ['boolean'],
            'video_quality_targets' => ['required', 'string', 'regex:/^\d+(,\d+)*$/', 'max:100'],
            'interactive_video_enabled' => ['boolean'],
            'institution_university' => ['nullable', 'string', 'max:255'],
            'institution_college' => ['nullable', 'string', 'max:255'],
            'thesis_departments' => ['nullable', 'string', 'max:5000'],
            'thesis_subjects' => ['nullable', 'string', 'max:5000'],
            'oai_enabled' => ['boolean'],
            'work_day_start' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'logo' => ['nullable', 'image', 'max:1024'],
            'header_image' => ['nullable', 'image', 'max:2048'],
            'ai_api_key' => ['nullable', 'string', 'max:300'],
            'ai_model' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9.\-]+$/'],
            'ai_clear' => ['nullable', 'boolean'],
        ]);
        // Kept encrypted; an empty field keeps the saved key.
        if ($request->boolean('ai_clear')) {
            $data['ai_api_key'] = '';
        } elseif (filled($data['ai_api_key'] ?? null)) {
            $data['ai_api_key'] = \Illuminate\Support\Facades\Crypt::encryptString(trim($data['ai_api_key']));
        } else {
            unset($data['ai_api_key']);
        }
        unset($data['ai_clear']);
        if (blank($data['ai_model'] ?? null)) {
            unset($data['ai_model']);
        }

        $user = $request->user();
        $canAppearance = $user->hasAdminCapability('can_manage_appearance');
        $canSettings = $user->hasAdminCapability('can_manage_settings');
        $appearanceFields = ['site_name', 'active_skin', 'custom_css', 'logo_path', 'header_image_path'];

        if ($request->hasFile('logo') && $canAppearance) {
            $data['logo_path'] = $request->file('logo')->store('branding', 'public');
        }

        if ($request->hasFile('header_image') && $canAppearance) {
            $data['header_image_path'] = $request->file('header_image')->store('branding', 'public');
        }

        foreach (['registration_enabled', 'enable_pretty_links', 'global_search', 'content_indexing_enabled', 'thumbnails_enabled', 'video_transcoding_enabled', 'interactive_video_enabled', 'oai_enabled'] as $boolField) {
            $data[$boolField] = $request->boolean($boolField) ? '1' : '0';
        }

        unset($data['logo'], $data['header_image']);

        if (! $canSettings) {
            $data = array_intersect_key($data, array_flip($appearanceFields));
        } elseif (! $canAppearance) {
            $data = array_diff_key($data, array_flip($appearanceFields));
        }

        Setting::setMany($data);

        ActivityLog::record('admin.settings_updated', __('Updated general settings'));

        return back()->with('success', __('Settings saved.'));
    }
}
