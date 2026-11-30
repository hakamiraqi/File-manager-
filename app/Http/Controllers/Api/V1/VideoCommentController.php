<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\File;
use App\Models\VideoComment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON mirror of App\Http\Controllers\VideoCommentController for the
 * Flutter app.
 */
class VideoCommentController extends Controller
{
    public function index(Request $request, File $file): JsonResponse
    {
        $this->authorize('view', $file);

        $comments = $file->comments()
            ->with('user:id,name')
            ->whereNull('parent_id')
            ->orderBy('created_at')
            ->get(['id', 'user_id', 'body', 'timestamp_seconds', 'created_at']);

        return response()->json(['comments' => $comments]);
    }

    public function store(Request $request, File $file): JsonResponse
    {
        $this->authorize('view', $file);

        if (! $request->user()->canPerform('comment')) {
            throw new AuthorizationException(__('You do not have permission to comment on videos.'));
        }

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'timestamp_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $comment = VideoComment::create([
            'file_id' => $file->id,
            'user_id' => $request->user()->id,
            'body' => $data['body'],
            'timestamp_seconds' => $data['timestamp_seconds'] ?? null,
        ]);
        \App\Services\Notify::to($file->user, 'files', 'video_comment', __('New comment on «:name»', ['name' => $file->name]),
            $request->user()->name.': '.\Illuminate\Support\Str::limit($data['body'], 140), route('dashboard', $file->folder_id ? ['folder' => $file->folder_id] : [], false), $request->user());

        ActivityLog::record('video_comment.created', __('Commented on video ":name"', ['name' => $file->name]), $file);

        return response()->json([
            'comment' => $comment->load('user:id,name'),
        ], 201);
    }

    public function destroy(Request $request, VideoComment $comment): JsonResponse
    {
        if ($comment->user_id !== $request->user()->id) {
            $this->authorize('update', $comment->file);
        }

        $file = $comment->file;
        $comment->delete();

        ActivityLog::record('video_comment.deleted', __('Deleted a comment from video ":name"', ['name' => $file->name]), $file);

        return response()->json(['message' => __('Comment deleted.')]);
    }
}
