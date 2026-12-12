<?php

namespace App\Notifications\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class ClientRequestDeclined extends TaskNotification
{
    public function __construct(public Task $task, public User $reviewer) {}

    public function task(): Task
    {
        return $this->task;
    }

    public function actor(): User
    {
        return $this->reviewer;
    }

    public function message(): string
    {
        return __(':name declined your request', ['name' => $this->reviewer->name]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('[:project] Request declined: :title', ['project' => $this->task->project->name, 'title' => $this->task->title]))
            ->greeting(e($this->message()))
            ->line('**'.e($this->task->title).'**');

        if ($this->task->decline_reason !== null) {
            $message->line(e($this->task->decline_reason));
        }

        return $message->action(__('Open request'), $this->task->url());
    }
}
