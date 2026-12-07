<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ChairmanComment;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Chairman's comments (2026-12-03, the boss): an admin or the Head of Execution comments on an RM's account; the RM
 * reads them on their dashboard (RmDashboardController marks them read).
 */
class ChairmanCommentController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeWriter($request->user());
        $rms = User::assignableRms()->with('supervisor:id,name')->orderBy('name')->get(['id', 'name', 'supervisor_id']);
        $rmId = ctype_digit((string) $request->query('rm')) ? (int) $request->query('rm') : null;

        return view('admin.chairman-comments.index', [
            'rms' => $rms,
            'selected' => $rmId ? $rms->firstWhere('id', $rmId) : null,
            'comments' => ChairmanComment::query()->with(['rm:id,name', 'author:id,name'])
                ->when($rmId, fn ($q, $id) => $q->where('rm_id', $id))
                ->latest()->limit(100)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWriter($request->user());
        $data = $request->validate([
            'rm_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', User::ROLE_RM)],
            'body' => ['required', 'string', 'min:2', 'max:3000'],
        ], ['rm_id.required' => 'Choose the RM.', 'rm_id.exists' => 'Choose the RM.', 'body.required' => 'Write the comment.']);

        $comment = ChairmanComment::create(['rm_id' => $data['rm_id'], 'author_id' => $request->user()->id, 'body' => trim($data['body'])]);
        AuditLog::record('chairman_comment.created', $comment->rm, ['rm' => $comment->rm->name, 'comment' => $comment->body]);

        return redirect()->route('admin.chairman-comments.index', ['rm' => $comment->rm_id])->with('status', 'Comment sent to '.$comment->rm->name.'.');
    }

    public function destroy(Request $request, ChairmanComment $comment): RedirectResponse
    {
        $this->authorizeWriter($request->user());
        AuditLog::record('chairman_comment.removed', $comment->rm, ['rm' => $comment->rm?->name, 'comment' => $comment->body]);
        $comment->delete();

        return back()->with('status', 'Comment removed.');
    }

    private function authorizeWriter(User $user): void
    {
        abort_unless($user->canWriteChairmanComments(), 403, 'Only an admin, the Head of Execution or the Head of Sales writes chairman\'s comments.');
    }
}
