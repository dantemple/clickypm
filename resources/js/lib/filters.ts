import { isOverdue, todayString } from '@/lib/tasks';
import type { DueFilter, Member, Tag, Task, TaskFilters } from '@/types';

/** Stands for "unassigned" and "no priority" in a filter's id lists. */
export const NONE = 0;

export const DUE_LABELS: Record<DueFilter, string> = {
    overdue: 'Overdue',
    today: 'Due today',
    week: 'Due in the next 7 days',
    none: 'No due date',
};

/**
 * The filters with anything stale taken out: people who have left the
 * workspace and tags that were deleted would otherwise hide every task
 * with no way to see why.
 */
export function cleanFilters(
    filters: TaskFilters | undefined,
    members: Member[],
    tags: Tag[],
): Required<TaskFilters> {
    const memberIds = new Set(members.map((member) => member.id));
    const tagIds = new Set(tags.map((tag) => tag.id));

    return {
        assignees: (filters?.assignees ?? []).filter(
            (id) => id === NONE || memberIds.has(id),
        ),
        priorities: filters?.priorities ?? [],
        tags: (filters?.tags ?? []).filter((id) => tagIds.has(id)),
        due: filters?.due ?? null,
    };
}

/** How many kinds of filter are set, for the button's badge. */
export function countFilters(filters: Required<TaskFilters>): number {
    return (
        Number(filters.assignees.length > 0) +
        Number(filters.priorities.length > 0) +
        Number(filters.tags.length > 0) +
        Number(filters.due !== null)
    );
}

/** A date `days` after the given YYYY-MM-DD one, in the same format. */
function addDays(date: string, days: number): string {
    const [year, month, day] = date.split('-').map(Number);
    const next = new Date(year, month - 1, day + days);
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${next.getFullYear()}-${pad(next.getMonth() + 1)}-${pad(next.getDate())}`;
}

function matchesDue(task: Task, due: DueFilter, today: string): boolean {
    switch (due) {
        case 'overdue':
            return isOverdue(task);
        case 'today':
            return task.due_date === today;
        case 'week':
            return (
                !!task.due_date &&
                task.due_date >= today &&
                task.due_date <= addDays(today, 6)
            );
        case 'none':
            return task.due_date === null;
    }
}

/** Whether a task passes every filter that is set. */
export function matchesFilters(
    task: Task,
    filters: Required<TaskFilters>,
    today: string = todayString(),
): boolean {
    return (
        (filters.assignees.length === 0 ||
            filters.assignees.includes(task.assignee_id ?? NONE)) &&
        (filters.priorities.length === 0 ||
            filters.priorities.includes(task.priority ?? NONE)) &&
        (filters.tags.length === 0 ||
            task.tags.some((tag) => filters.tags.includes(tag.id))) &&
        (filters.due === null || matchesDue(task, filters.due, today))
    );
}
