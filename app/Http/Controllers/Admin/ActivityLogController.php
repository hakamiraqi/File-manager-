<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Analytics\StaffAnalytics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * سجل النشاطات (redesigned 2026-11-05, by request): a timeline with filters
 * for period, employee, role, kind of activity, single action and text.
 */
class ActivityLogController extends Controller
{
    /** Name of every action the app records (translated where shown). */
    public const LABELS = [
        'file.uploaded' => 'Uploaded a file',
        'file.remote_uploaded' => 'Uploaded a file from a link',
        'file.updated' => 'Edited a file',
        'file.copied' => 'Copied a file',
        'file.trashed' => 'Deleted a file',
        'file.downloaded' => 'Downloaded a file',
        'file.bulk_download' => 'Downloaded several files (ZIP)',
        'folder.created' => 'Created a folder',
        'folder.updated' => 'Edited a folder',
        'folder.copied' => 'Copied a folder',
        'folder.trashed' => 'Deleted a folder',
        'trash.emptied' => 'Emptied the trash',
        'thesis.imported' => 'Imported theses',
        'share.created' => 'Created a share link',
        'share.emailed' => 'Emailed a link',
        'share.revoked' => 'Revoked a share link',
        'share.downloaded' => 'Downloaded via a share link',
        'playlist.created' => 'Created a playlist',
        'playlist.deleted' => 'Deleted a playlist',
        'subtitle.uploaded' => 'Uploaded subtitles',
        'subtitle.deleted' => 'Deleted subtitles',
        'video_comment.created' => 'Commented on a video',
        'video_comment.deleted' => 'Deleted a comment',
        'video_question.created' => 'Added a video question',
        'video_question.updated' => 'Edited a question',
        'video_question.deleted' => 'Deleted a question',
        'video_question.imported' => 'Imported questions',
        'library.book_created' => 'Added a book',
        'library.book_updated' => 'Edited a book',
        'library.book_deleted' => 'Deleted a book',
        'library.import' => 'Imported books',
        'library.loan' => 'Loan',
        'library.return' => 'Return',
        'library.renew' => 'Renewed a loan',
        'library.hold' => 'Hold',
        'library.fine_paid' => 'Paid a fine',
        'library.fine_waived' => 'Waived a fine',
        'library.rfid' => 'Linked an RFID tag',
        'library.inventory' => 'Inventory',
        'library.shelving' => 'Shelving',
        'admin.user_created' => 'Added a user',
        'admin.user_updated' => 'Edited a user',
        'admin.user_deleted' => 'Deleted a user',
        'admin.settings_updated' => 'Changed settings',
        'admin.permissions_updated' => 'Changed permissions',
        'admin.security_updated' => 'Changed security',
        'admin.mail_settings_updated' => 'Changed mail settings',
        'admin.translation_updated' => 'Changed translations',
        'admin.ip_rule_added' => 'Added an IP rule',
        'admin.ip_rule_removed' => 'Removed an IP rule',
    ];

    /** Kinds of activity for the filter chips; the analytics groups plus admin and media. */
    public static function kinds(): array
    {
        return StaffAnalytics::CATEGORIES + [
            'admin' => array_values(array_filter(array_keys(self::LABELS), fn ($a) => str_starts_with($a, 'admin.'))),
            'media' => ['playlist.created', 'playlist.deleted', 'subtitle.deleted', 'video_comment.created', 'video_comment.deleted', 'video_question.deleted', 'share.revoked', 'share.downloaded', 'file.copied', 'folder.copied'],
        ];
    }

    public function index(Request $request, StaffAnalytics $analytics): Response
    {
        $filters = $this->filters($request);
        $period = $this->period($filters, $analytics);

        $logs = $this->query($filters, $period, true)
            ->with(['user:id,name,email,role,avatar_path', 'subject'])
            ->latest('created_at')->latest('id')
            ->paginate(40)
            ->withQueryString();

        $logs->getCollection()->transform(fn (ActivityLog $log) => [
            'id' => $log->id,
            'action' => $log->action,
            'label' => __(self::LABELS[$log->action] ?? $log->action),
            'kind' => $this->kindOf($log->action),
            'description' => $log->description,
            'created_at' => $log->created_at?->toIso8601String(),
            'ip' => $log->ip_address,
            'agent' => $log->user_agent,
            'user' => $log->user ? [
                'id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email,
                'role' => $log->user->role, 'avatar_url' => $log->user->avatar_url,
            ] : null,
            'subject' => $log->subject ? [
                'type' => $log->subject_type,
                'id' => $log->subject->getKey(),
                'name' => $log->subject->name ?? $log->subject->title ?? null,
                'folder_id' => $log->subject_type === 'file' ? $log->subject->folder_id : ($log->subject_type === 'folder' ? $log->subject->getKey() : null),
            ] : null,
        ]);

        // Counts per kind for the chips (every filter except the kind itself).
        $kindCounts = [];
        $base = $this->query(array_merge($filters, ['kind' => null, 'action' => null]), $period, true);
        $byAction = (clone $base)->selectRaw('action, COUNT(*) as c')->groupBy('action')->pluck('c', 'action');
        foreach (self::kinds() as $kind => $actions) {
            $kindCounts[$kind] = (int) $byAction->only($actions)->sum();
        }
        $kindCounts['all'] = (int) $byAction->sum();
        $kindCounts['other'] = $kindCounts['all'] - (int) $byAction->only(array_merge(...array_values(self::kinds())))->sum();

        return Inertia::render('Admin/ActivityLog', [
            'logs' => $logs,
            'filters' => $filters,
            'period' => $period ? ['from' => $period['from']->toDateString(), 'to' => $period['to']->subSecond()->toDateString()] : null,
            'kindCounts' => $kindCounts,
            'labels' => array_map(fn ($l) => __($l), self::LABELS),
            'kinds' => [...array_keys(self::kinds()), 'other'],
            'users' => User::query()->orderBy('name')->limit(1000)->get(['id', 'name', 'role']),
            'roles' => User::query()->distinct()->orderBy('role')->pluck('role'),
            'shiftStart' => $analytics->shiftStartTime(),
        ]);
    }

    /** The filtered log as CSV (opens in Excel). */
    public function export(Request $request, StaffAnalytics $analytics): StreamedResponse
    {
        $filters = $this->filters($request);
        $period = $this->period($filters, $analytics);
        $rows = $this->query($filters, $period, true)->with('user:id,name,role')->latest('created_at')->limit(20000)->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [__('Date and time (:tz)', ['tz' => \App\Support\LocalTime::zone()]), __('User'), __('Role'), __('Activity'), __('Details'), __('IP address')]);
            foreach ($rows as $log) {
                fputcsv($out, [
                    $log->created_at?->timezone(\App\Support\LocalTime::zone())->format('Y-m-d H:i'),
                    $log->user?->name ?? __('System / visitor'),
                    $log->user?->role,
                    __(self::LABELS[$log->action] ?? $log->action),
                    $log->description,
                    $log->ip_address,
                ]);
            }
            fclose($out);
        }, 'activity-'.now(\App\Support\LocalTime::zone())->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'preset' => ['nullable', 'string', 'in:all,'.implode(',', StaffAnalytics::PRESETS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'user' => ['nullable', 'integer'],
            'role' => ['nullable', 'string', 'max:40'],
            'kind' => ['nullable', 'string', 'in:other,'.implode(',', array_keys(self::kinds()))],
            'action' => ['nullable', 'string', 'max:60'],
            'q' => ['nullable', 'string', 'max:100'],
            // Older links used user_id.
            'user_id' => ['nullable', 'integer'],
        ]);

        return [
            'preset' => $data['preset'] ?? 'all',
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'user' => $data['user'] ?? $data['user_id'] ?? null,
            'role' => $data['role'] ?? null,
            'kind' => $data['kind'] ?? null,
            'action' => $data['action'] ?? null,
            'q' => trim((string) ($data['q'] ?? '')) ?: null,
        ];
    }

    private function period(array $filters, StaffAnalytics $analytics): ?array
    {
        return $filters['preset'] === 'all' ? null : $analytics->period($filters['preset'], $filters['from'], $filters['to']);
    }

    private function query(array $filters, ?array $period, bool $withPeriod): Builder
    {
        $kinds = self::kinds();

        return ActivityLog::query()
            ->when($withPeriod && $period, fn ($q) => $q->where('created_at', '>=', $period['from']->utc())->where('created_at', '<', $period['to']->utc()))
            ->when($filters['user'], fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['role'], fn ($q, $role) => $q->whereIn('user_id', User::where('role', $role)->select('id')))
            ->when($filters['kind'], function ($q, $kind) use ($kinds) {
                $kind === 'other'
                    ? $q->whereNotIn('action', array_merge(...array_values($kinds)))
                    : $q->whereIn('action', $kinds[$kind]);
            })
            ->when($filters['action'], fn ($q, $a) => $q->where('action', $a))
            ->when($filters['q'], fn ($q, $text) => $q->where(fn ($w) => $w
                ->where('description', 'like', "%{$text}%")
                ->orWhere('ip_address', 'like', "%{$text}%")
                ->orWhereIn('user_id', User::where('name', 'like', "%{$text}%")->select('id'))));
    }

    private function kindOf(string $action): string
    {
        foreach (self::kinds() as $kind => $actions) {
            if (in_array($action, $actions, true)) {
                return $kind;
            }
        }

        return 'other';
    }
}
