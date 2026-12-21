<?php

namespace App\Enums;

/**
 * The kinds of activity the workspace's feed shows and can be narrowed to.
 * Anything not listed here (tags, descriptions, subtasks and other small
 * edits) stays in the task's own history.
 */
enum ActivityFilter: string
{
    case Status = 'status';
    case Comments = 'comments';
    case Tasks = 'tasks';
    case Planning = 'planning';
    case Files = 'files';
    case Approvals = 'approvals';

    /**
     * Get the display label for the filter.
     */
    public function label(): string
    {
        return match ($this) {
            self::Status => 'Status changes',
            self::Comments => 'Comments',
            self::Tasks => 'New tasks and requests',
            self::Planning => 'Assignees and due dates',
            self::Files => 'Files',
            self::Approvals => 'Approvals',
        };
    }

    /**
     * The task history types it covers. Comments aren't part of the history.
     *
     * @return array<int, string>
     */
    public function types(): array
    {
        return match ($this) {
            self::Status => ['status'],
            self::Comments => [],
            self::Tasks => ['created', 'requested', 'accepted', 'declined', 'restored'],
            self::Planning => ['assigned', 'unassigned', 'due_date'],
            self::Files => ['attachment_added'],
            self::Approvals => ['approval_requested', 'approval_approved', 'approval_changes'],
        };
    }
}
