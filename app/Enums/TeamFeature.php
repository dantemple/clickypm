<?php

namespace App\Enums;

/**
 * Optional modules a workspace can switch on. Off by default; switching one
 * off hides it but keeps its data.
 */
enum TeamFeature: string
{
    case Gantt = 'gantt';
    case GitHub = 'github';
    case Approvals = 'approvals';
    case Assistant = 'assistant';

    /**
     * Get the display label for the feature.
     */
    public function label(): string
    {
        return match ($this) {
            self::Gantt => 'Gantt charts',
            self::GitHub => 'GitHub',
            self::Approvals => 'Client approvals',
            self::Assistant => 'Ask',
        };
    }

    /**
     * What the feature adds, for the settings page.
     */
    public function description(): string
    {
        return match ($this) {
            self::Gantt => 'A Gantt view for projects, with start dates and milestones on tasks.',
            self::GitHub => 'Pull requests and commits that mention a task key (WEB-42) show up on the task, and can move it along as they open and merge.',
            self::Approvals => 'Ask a client to approve a task or request changes. Decisions appear in the task history.',
            self::Assistant => 'An Ask page where members put questions about the workspace and get answers drawn from its projects, tasks and comments. Questions and the task details needed to answer them are sent to Anthropic\'s Claude.',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * The features as options for the frontend.
     *
     * @return array<int, array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $feature) => ['value' => $feature->value, 'label' => $feature->label(), 'description' => $feature->description()],
            self::cases(),
        );
    }
}
