<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminUserResource;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    private const CAPABILITY_FIELDS = [
        'can_manage_appearance', 'can_manage_users', 'can_manage_translations',
        'can_view_statistics', 'can_manage_settings',
    ];

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->string('q'));

        $users = User::query()
            ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return response()->json([
            'users' => AdminUserResource::collection($users->items()),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
            'role' => ['required', 'in:admin,editor,contributor,user'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:1'],
            'can_manage_appearance' => ['boolean'],
            'can_manage_users' => ['boolean'],
            'can_manage_translations' => ['boolean'],
            'can_view_statistics' => ['boolean'],
            'can_manage_settings' => ['boolean'],
        ]);

        // Only the master admin may create another admin at all: the
        // "admin" role bypasses every per-file ownership check regardless
        // of capability flags, so a merely "manage-users" sub-admin must
        // not be able to mint a peer with full cross-user file access.
        abort_if($data['role'] === 'admin' && ! $request->user()->is_master_admin, 403, __('Creating an admin account needs the master admin.'));

        if (! $request->user()->is_master_admin) {
            foreach (self::CAPABILITY_FIELDS as $field) {
                unset($data[$field]);
            }
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
            'storage_quota_bytes' => isset($data['storage_quota_mb']) ? $data['storage_quota_mb'] * 1024 * 1024 : null,
            'email_verified_at' => now(),
            ...array_intersect_key($data, array_flip(self::CAPABILITY_FIELDS)),
        ]);

        ActivityLog::record('admin.user_created', __('Created user ":name"', ['name' => $data['name']]));

        return response()->json(['user' => new AdminUserResource($user)], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_if($user->is_master_admin && ! $request->user()->is_master_admin, 403, __('The master admin account cannot be edited.'));

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'unique:users,email,'.$user->id],
            'role' => ['sometimes', 'in:admin,editor,contributor,user'],
            'is_active' => ['sometimes', 'boolean'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:1'],
            'password' => ['nullable', Password::defaults()],
            'can_manage_appearance' => ['boolean'],
            'can_manage_users' => ['boolean'],
            'can_manage_translations' => ['boolean'],
            'can_view_statistics' => ['boolean'],
            'can_manage_settings' => ['boolean'],
        ]);

        abort_if(($data['role'] ?? null) === 'admin' && $user->role !== 'admin' && ! $request->user()->is_master_admin, 403, __('Promoting a user to admin needs the master admin.'));

        if (! $request->user()->is_master_admin) {
            foreach (self::CAPABILITY_FIELDS as $field) {
                unset($data[$field]);
            }
        }

        if (array_key_exists('storage_quota_mb', $data)) {
            $data['storage_quota_bytes'] = $data['storage_quota_mb'] ? $data['storage_quota_mb'] * 1024 * 1024 : null;
            unset($data['storage_quota_mb']);
        }

        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);

        ActivityLog::record('admin.user_updated', __('Updated user ":name"', ['name' => $user->name]));

        return response()->json(['user' => new AdminUserResource($user)]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        abort_if($user->id === $request->user()->id, 422, __('You cannot delete your own account.'));
        abort_if($user->is_master_admin, 403, __('The master admin account cannot be deleted.'));

        Storage::disk(config('filenest.disk'))->deleteDirectory((string) $user->id);
        $user->delete();

        ActivityLog::record('admin.user_deleted', __('Deleted user ":name"', ['name' => $user->name]));

        return response()->json(['message' => __('User and all their files deleted.')]);
    }
}
