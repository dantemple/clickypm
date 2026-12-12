<?php

namespace App\Notifications\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class ApprovalChanged extends TaskNotification
{
    private string $state;

    public function __construct(public Task $task, public User $author)
    {
        $this->state = $task->approval['state'];
    }

    public function task(): Task
    {
        return $this->task;
    }

    public function actor(): User
    {
        return $this->author;
    }

    public function message(): string
    {
        return __(match ($this->state) {
            'approved' => ':name approved this task',
            'changes' => ':name requested changes',
            default => ':name requested your approval',
        }, ['name' => $this->author->name]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('['.$this->task->project->name.'] '.$this->message())
            ->line(e($this->message()))
            ->line(e($this->task->title))
            ->action(__('Open task'), $this->task->url());
    }
}
