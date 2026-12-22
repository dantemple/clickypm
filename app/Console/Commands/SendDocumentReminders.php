<?php

namespace App\Console\Commands;

use App\Actions\Tasks\CreateTask;
use App\Models\ProjectDocument;
use App\Models\User;
use App\Notifications\DocumentRenewal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendDocumentReminders extends Command
{
    protected $signature = 'documents:send-renewal-reminders';

    protected $description = 'Send renewal emails and create scheduled renewal tasks';

    public function handle(CreateTask $create): int
    {
        $today = today();
        $failed = false;
        $documents = ProjectDocument::query()->whereNull('archived_at')->whereNotNull('remind_user_id')->whereNotNull('remind_days')
            ->where('expires_on', '>=', $today->toDateString())->where('expires_on', '<', $today->copy()->addDays(91)->toDateString())
            ->where(fn ($query) => $query
                ->where(fn ($email) => $email->whereNull('reminded_at')->whereIn('renewal_mode', ['email', 'both']))
                ->orWhere(fn ($task) => $task->whereIn('renewal_mode', ['task', 'both'])->whereNotExists(ProjectDocument::renewalForExpiry())))
            ->whereHas('project', fn ($query) => $query->active()->whereHas('team'))
            ->with('project.team')->lazyById();

        foreach ($documents as $document) {
            if ($document->expires_on->subDays($document->remind_days)->gt($today)) {
                continue;
            }

            $recipient = $document->project->team->members()->whereKey($document->remind_user_id)->wherePivot('role', '!=', 'client')->first();
            if (! $recipient || ! $document->mayRead($recipient, $document->project->team)) {
                continue;
            }

            try {
                if ($document->renewal_mode !== 'email') {
                    $this->createRenewal($document, $recipient, $create);
                }
                if ($document->renewal_mode !== 'task' && ! $document->reminded_at) {
                    $this->sendEmail($document, $recipient);
                }
            } catch (Throwable $error) {
                report($error);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function createRenewal(ProjectDocument $document, User $recipient, CreateTask $create): void
    {
        DB::transaction(function () use ($document, $recipient, $create) {
            $current = ProjectDocument::query()->whereKey($document->id)
                ->whereDate('expires_on', $document->expires_on->toDateString())
                ->where('remind_user_id', $recipient->id)->where('remind_days', $document->remind_days)
                ->whereIn('renewal_mode', ['both', 'task'])
                ->whereHas('project', fn ($query) => $query->active()->where('team_id', $document->project->team_id))
                ->lockForUpdate()->first();
            if (! $current || $current->archived_at || ! $current->mayRead($recipient, $document->project->team)) {
                return;
            }

            $expiry = $current->expires_on->toDateString();
            $key = ['document_id' => $current->id, 'expires_on' => $expiry];
            if (DB::table('document_renewals')->where($key)->exists()) {
                return;
            }

            // A project task may be visible to clients long after the file
            // stops being shared. Keep the file link in the staff-only panel.
            $title = $document->project->hidden_from_clients && ! $current->restricted
                ? __('Renew :name', ['name' => $current->display_name ?? $current->name])
                : __('Renew project document #:id', ['id' => $current->id]);
            $task = $create->handle($recipient, $document->project, [
                'title' => Str::limit($title, 250),
                'due_date' => $expiry,
                'assignee_id' => $recipient->id,
            ]);
            DB::table('document_renewals')->insert([...$key, 'task_id' => $task->id]);
            $current->record('Created renewal task');
            $current->touch();
        });
    }

    private function sendEmail(ProjectDocument $document, User $recipient): void
    {
        $claim = ProjectDocument::query()->whereKey($document->id)->whereNull('reminded_at')->whereNull('archived_at')->visibleTo($recipient, $document->project->team)
            ->whereIn('renewal_mode', ['email', 'both'])
            ->whereDate('expires_on', $document->expires_on->toDateString())->where('remind_days', $document->remind_days)->where('remind_user_id', $recipient->id);
        $sentAt = now();
        if (! $claim->update(['reminded_at' => $sentAt])) {
            return;
        }
        try {
            $recipient->notify(new DocumentRenewal($document));
        } catch (Throwable $error) {
            ProjectDocument::whereKey($document->id)->where('reminded_at', $sentAt)->update(['reminded_at' => null]);
            throw $error;
        }
    }
}
