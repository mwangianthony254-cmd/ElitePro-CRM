<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ClientUpdate;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Notifications\ProjectProgress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Turns audit entries on selected projects into alerts for the reporting line,
 * and into emails for the client at a few key points. Clients never see tasks,
 * comments or anything else internal.
 */
class ProjectAlerts
{
    private const ACTIONS = ['created', 'updated', 'deleted', 'submitted', 'assigned', 'unassigned'];

    private const CLIENT_STATUS = [
        'in_progress' => 'Work on your project "%s" is in progress.',
        'under_review' => 'Your project "%s" is now in its final review.',
        'on_hold' => 'Your project "%s" is on hold for now.',
        'completed' => 'Your project "%s" is complete. Thank you for working with us.',
    ];

    public function handle(ActivityLog $log, ?Model $subject): void
    {
        if (! $subject || ! in_array($log->action, self::ACTIONS, true) || ! ($id = $this->projectId($log, $subject))) {
            return;
        }
        $project = Project::find($id);
        if ($project?->notify_line) {
            $rows = $this->line($project)->where('id', '!=', $log->user_id)
                ->map(fn ($u) => ['user_id' => $u->id, 'project_id' => $id, 'activity_log_id' => $log->id, 'created_at' => $log->created_at])->values()->all();
            DB::table('alerts')->insert($rows);
        }
        if ($project?->client_contact_id && ($message = $this->clientMessage($log, $subject, $project))) {
            $this->queue($project, $message);
        }
    }

    /** The project manager and everyone above them who can sign in and see projects. */
    public function line(Project $project): Collection
    {
        $line = collect();
        $seen = [];
        $next = $project->manager_id;
        while ($next && ! isset($seen[$next])) {
            $seen[$next] = true;
            $user = User::withTrashed()->with('role.permissions')->find($next);
            // Someone who has left is skipped, but the people above them are still told.
            if ($user && ! $user->trashed() && $user->hasPermission('projects.view_all')) {
                $line->push($user);
            }
            $next = $user?->reports_to;
        }

        return $line;
    }

    public function queue(Project $project, string $message, ?int $author = null): ClientUpdate
    {
        $update = ClientUpdate::create(['project_id' => $project->id, 'client_contact_id' => $project->client_contact_id, 'message' => $message, 'created_by' => $author]);
        $this->sendLater($update);

        return $update;
    }

    /** Sends once the change is saved and the person has their answer, so a slow mail server delays nobody. */
    public function sendLater(ClientUpdate $update): void
    {
        DB::afterCommit(fn () => app()->terminating(fn () => $this->send($update->id)));
    }

    private function send(int $id): void
    {
        // Claiming the row first means that it can never go out twice.
        $row = ClientUpdate::whereKey($id);
        if (! (clone $row)->where('status', 'pending')->update(['status' => 'sending'])) {
            return;
        }
        try {
            $update = ClientUpdate::with('contact', 'project')->findOrFail($id);
            if (! $update->project || ! $update->contact?->email || $update->contact->erased_at) {
                $row->update(['status' => 'failed']);

                return;
            }
            Notification::route('mail', $update->contact->email)
                ->notifyNow(new ProjectProgress($update, User::where('active', true)->find($update->project->manager_id)));
            $row->update(self::emailReady() ? ['status' => 'sent', 'sent_at' => now()] : ['status' => 'logged']);
        } catch (Throwable $e) {
            report($e);
            $row->update(['status' => 'failed']);
        }
    }

    /** False while emails are only written to the log file. */
    public static function emailReady(): bool
    {
        return config('mail.default') !== 'log';
    }

    /** An audit entry in everyday words. */
    public static function describe(ActivityLog $log): string
    {
        $text = str_replace(['Project Task ', 'Project Milestone ', 'Project Deliverable '], ['Task ', 'Milestone ', 'Deliverable '], $log->description);
        if ($log->action === 'created' && in_array($log->subject_type, ['project_comment', 'client_update', 'document_version'], true)) {
            return ['project_comment' => 'New comment', 'client_update' => 'Update written to the client', 'document_version' => 'New version of a document'][$log->subject_type];
        }
        if ($log->action !== 'updated' || ! $log->changes) {
            return $text;
        }
        $to = array_map(fn ($c) => $c['to'] ?? null, $log->changes);
        $what = match (true) {
            isset($to['status']) => match ($to['status']) {
                'approved' => 'approved', 'revision_requested' => 'sent back for revision',
                default => 'moved to '.str_replace('_', ' ', $to['status'] === 'todo' ? 'to do' : $to['status']),
            },
            $log->subject_type === 'project_milestone' && array_key_exists('completed_at', $to) => $to['completed_at'] ? 'completed' : 'reopened',
            isset($to['progress']) => "is now {$to['progress']}% complete",
            array_key_exists('assignee_id', $to) => $to['assignee_id'] ? 'given to someone else' : 'no longer assigned to anyone',
            array_key_exists('due_date', $to) => 'has a new due date',
            array_key_exists('notify_line', $to) || array_key_exists('client_contact_id', $to) => 'notification settings changed',
            default => 'updated',
        };

        return preg_replace('/ updated$/', " $what", $text);
    }

    private function projectId(ActivityLog $log, Model $m): ?int
    {
        return match ($log->subject_type) {
            'project' => $m->id,
            // Sending in a file already has its own "submitted" entry.
            'project_deliverable' => $log->action === 'updated' && ($log->changes['status']['to'] ?? null) === 'submitted' ? null : $m->project_id,
            'project_task', 'project_milestone', 'project_comment' => $m->project_id,
            'client_update' => $m->created_by && $log->action === 'created' ? $m->project_id : null,
            'document' => $m instanceof Document && $m->category !== 'deliverable' ? $m->project_id : null,
            'document_version' => $m instanceof DocumentVersion && $m->version > 1
                ? Document::whereKey($m->document_id)->where('category', '!=', 'deliverable')->value('project_id') : null,
            default => null,
        };
    }

    private function clientMessage(ActivityLog $log, Model $subject, Project $project): ?string
    {
        if ($log->action !== 'updated') {
            return null;
        }
        $status = $log->changes['status']['to'] ?? null;
        $message = match ($log->subject_type) {
            'project' => isset(self::CLIENT_STATUS[$status]) ? sprintf(self::CLIENT_STATUS[$status], $project->name) : null,
            'project_milestone' => ($log->changes['completed_at']['to'] ?? null) ? "We have completed the milestone \"{$subject->name}\" on your project \"{$project->name}\"." : null,
            'project_deliverable' => $status === 'approved' ? "\"{$subject->title}\" for your project \"{$project->name}\" is finished and has passed our internal review." : null,
            default => null,
        };
        $progress = $message && $status !== 'completed' ? ProjectTask::where('project_id', $project->id)->avg('progress') : null;

        return $progress === null ? $message : $message."\nOverall progress: ".round($progress).'%.';
    }
}