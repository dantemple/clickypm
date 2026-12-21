<?php

namespace App\Notifications\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Several of a project's tasks were assigned to someone in one go.
 */
class TasksAssigned extends TaskNotification
{
    /** How many tasks the email lists by name. */
    private const LISTED = 20;

    /**
     * Create a new notification instance.
     *
     * @param  Collection<int, Task>  $tasks  Two or more tasks in one project.
     */
    public function __construct(public Collection $tasks, public ?User $assigner)
    {
        //
    }

    public function task(): Task
    {
        return $this->tasks->firstOrFail();
    }

    public function actor(): ?User
    {
        return $this->assigner;
    }

    public function message(): string
    {
        return __(':name assigned you :count tasks', [
            'name' => $this->assigner->name ?? __('Someone'),
            'count' => $this->tasks->count(),
        ]);
    }

    /**
     * The inbox entry names the first task and opens the project.
     */
    public function toArray(object $notifiable): array
    {
        $task = $this->task();

        return [
            ...parent::toArray($notifiable),
            'task' => [
                'id' => $task->id,
                'title' => __(':title and :count more', ['title' => $task->title, 'count' => $this->tasks->count() - 1]),
            ],
            'url' => $this->projectUrl(),
        ];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $project = $this->task()->project;
        $count = $this->tasks->count();

        $message = (new MailMessage)
            ->subject(__('[:project] :count tasks assigned to you', ['project' => $project->name, 'count' => $count]))
            ->greeting(__('New assignments'))
            ->line(__(':name assigned you :count tasks in :project:', [
                'name' => e($this->assigner->name ?? __('Someone')),
                'count' => $count,
                'project' => e($project->name),
            ]));

        $this->tasks->take(self::LISTED)
            ->each(fn (Task $task) => $message->line(sprintf('- [%s](%s)', e($task->title), $task->url())));

        if ($count > self::LISTED) {
            $message->line(__('…and :count more.', ['count' => $count - self::LISTED]));
        }

        return $message->action(__('Open project'), $this->projectUrl());
    }

    private function projectUrl(): string
    {
        $project = $this->task()->project;

        return route('projects.show', [$project->team, $project]);
    }
}
