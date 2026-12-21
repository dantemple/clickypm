import type { ReactNode } from 'react';
import { useProject } from '@/components/projects/project-context';
import {
    MemberAvatar,
    PriorityFlag,
    StatusBadge,
} from '@/components/tasks/pickers';
import type { GroupBy, Task, TaskInput } from '@/types';

export type TaskGrouping = Exclude<GroupBy, 'none'>;

export type TaskGroup = {
    key: string;
    label: ReactNode;
    tasks: Task[];
    /** What a task added to the group starts with. */
    defaults: TaskInput;
    /** The group for tasks without a value, such as "Unassigned". */
    isFallback?: boolean;
};

/**
 * Splits tasks into every status, priority or assignee, keeping their order.
 * Includes groups with no tasks in them.
 */
export function useTaskGroups(
    tasks: Task[],
    groupBy: TaskGrouping,
): TaskGroup[] {
    const { statuses, members, priorities } = useProject();

    if (groupBy === 'status') {
        return statuses.map((status) => ({
            key: `status-${status.id}`,
            label: <StatusBadge status={status} />,
            tasks: tasks.filter((task) => task.status_id === status.id),
            defaults: { status_id: status.id },
        }));
    }

    if (groupBy === 'priority') {
        return [
            ...priorities.map((priority) => ({
                key: `priority-${priority.value}`,
                label: (
                    <span className="flex items-center gap-1.5 font-medium">
                        <PriorityFlag priority={priority.value} />
                        {priority.label}
                    </span>
                ),
                tasks: tasks.filter((task) => task.priority === priority.value),
                defaults: { priority: priority.value },
            })),
            {
                key: 'priority-none',
                label: (
                    <span className="flex items-center gap-1.5 font-medium text-muted-foreground">
                        <PriorityFlag priority={null} /> No priority
                    </span>
                ),
                tasks: tasks.filter((task) => task.priority === null),
                defaults: {},
                isFallback: true,
            },
        ];
    }

    const memberIds = new Set(members.map((member) => member.id));

    return [
        ...members.map((member) => ({
            key: `assignee-${member.id}`,
            label: (
                <span className="flex items-center gap-2 font-medium">
                    <MemberAvatar member={member} className="size-5" />
                    {member.name}
                </span>
            ),
            tasks: tasks.filter((task) => task.assignee_id === member.id),
            defaults: { assignee_id: member.id },
        })),
        {
            key: 'assignee-none',
            label: (
                <span className="font-medium text-muted-foreground">
                    Unassigned
                </span>
            ),
            // Someone who has left the workspace doesn't take their tasks
            // out of sight with them.
            tasks: tasks.filter(
                (task) =>
                    task.assignee_id === null ||
                    !memberIds.has(task.assignee_id),
            ),
            defaults: {},
            isFallback: true,
        },
    ];
}
