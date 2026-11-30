<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\TranslationOverride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TranslationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $locale = in_array($request->string('locale')->toString(), array_keys(\App\Support\Locales::all()), true)
            ? $request->string('locale')->toString()
            : 'ar';

        $base = $this->baseStrings($locale);
        $overrides = TranslationOverride::forLocale($locale);

        $rows = collect($base)->keys()->merge(collect($overrides)->keys())->unique()->sort()->values()
            ->map(fn ($key) => [
                'key' => $key,
                'base' => $base[$key] ?? '',
                'value' => $overrides[$key] ?? $base[$key] ?? '',
                'overridden' => array_key_exists($key, $overrides),
            ]);

        return response()->json([
            'locale' => $locale,
            'locales' => \App\Support\Locales::all(),
            'rows' => $rows,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', 'max:10'],
            'key' => ['required', 'string', 'max:190'],
            'value' => ['required', 'string', 'max:1000'],
        ]);

        TranslationOverride::updateOrCreate(
            ['locale' => $data['locale'], 'key' => $data['key']],
            ['value' => $data['value']],
        );

        ActivityLog::record('admin.translation_updated', __('Updated translation ":key" (:locale)', ['key' => $data['key'], 'locale' => $data['locale']]));

        return response()->json(['message' => __('Translation saved.')]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', 'max:10'],
            'key' => ['required', 'string', 'max:190'],
        ]);

        TranslationOverride::where('locale', $data['locale'])->where('key', $data['key'])->delete();
        Cache::forget("translations.{$data['locale']}");

        return response()->json(['message' => __('Original text restored.')]);
    }

    /**
     * @return array<string, string>
     */
    private function baseStrings(string $locale): array
    {
        $path = lang_path("{$locale}.json");

        return is_file($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
    }
}
