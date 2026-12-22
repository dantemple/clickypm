<?php

namespace App\Notifications;

use App\Enums\ViewType;
use App\Models\ProjectDocument;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DocumentRenewal extends Notification
{
    public function __construct(public ProjectDocument $document) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $project = $this->document->project;
        $view = $project->views->firstWhere('type', ViewType::Documents);
        $url = $view ? route('projects.views.show', [$project->team, $project, $view, 'document' => $this->document->id]) : route('projects.show', [$project->team, $project]);

        return (new MailMessage)
            ->subject(__('Document renewal reminder'))
            ->line(__(':document in :project expires on :date.', [
                'document' => $this->document->display_name ?? $this->document->name,
                'project' => $project->name,
                'date' => $this->document->expires_on?->toFormattedDateString(),
            ]))
            ->action($view ? __('Open document') : __('Open project'), $url);
    }
}
