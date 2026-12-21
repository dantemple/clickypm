import { CircleDot, Flag, Trash2, UserRound, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useProject } from '@/components/projects/project-context';
import { MemberAvatar, PriorityFlag } from '@/components/tasks/pickers';
import { useTaskSelection } from '@/components/tasks/task-selection';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { celebrateCompletion } from '@/lib/task-effects';
import { deleteTasks, updateTasks } from '@/lib/tasks';
import type { Status } from '@/types';

/** Floats over the List and Table views while tasks are ticked. */
export function BulkActionBar() {
    const { project, statuses, members, priorities } = useProject();
    const { selected, clear } = useTaskSelection();
    const [saving, setSaving] = useState(false);
    const active = selected.length > 0;

    // Escape clears the selection, unless it's closing a menu or panel or
    // cancelling an edit.
    useEffect(() => {
        if (!active) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            const busy =
                event.defaultPrevented ||
                (event.target instanceof Element &&
                    event.target.closest(
                        'input, textarea, [role="dialog"], [role="menu"]',
                    ));

            if (event.key === 'Escape' && !busy) {
                clear();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [active, clear]);

    if (!active) {
        return null;
    }

    const ids = selected.map((task) => task.id);

    const update = (data: Parameters<typeof updateTasks>[2]) => {
        setSaving(true);
        updateTasks(project.id, ids, data, () => setSaving(false));
    };

    const setStatus = (status: Status) => {
        if (status.is_done) {
            selected
                .filter((task) => !task.completed_at)
                .forEach((task) => celebrateCompletion(task.id));
        }

        update({ status_id: status.id });
    };

    const remove = () => {
        setSaving(true);
        deleteTasks(project.id, ids, {
            onSuccess: clear,
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className="pointer-events-none sticky bottom-4 z-40 flex justify-center px-4 pb-4">
            <div
                role="toolbar"
                aria-label="Selected tasks"
                className="pointer-events-auto flex items-center gap-1 rounded-lg border bg-popover p-1.5 text-popover-foreground shadow-lg"
            >
                <span
                    aria-live="polite"
                    className="px-2 text-sm font-medium whitespace-nowrap"
                >
                    {selected.length} selected
                </span>

                <ActionMenu
                    icon={<CircleDot />}
                    label="Status"
                    disabled={saving}
                >
                    {statuses.map((status) => (
                        <DropdownMenuItem
                            key={status.id}
                            onSelect={() => setStatus(status)}
                        >
                            <span
                                className="size-2.5 rounded-full"
                                style={{ backgroundColor: status.color }}
                            />
                            {status.name}
                        </DropdownMenuItem>
                    ))}
                </ActionMenu>

                <ActionMenu
                    icon={<UserRound />}
                    label="Assignee"
                    disabled={saving}
                >
                    {members.map((member) => (
                        <DropdownMenuItem
                            key={member.id}
                            onSelect={() => update({ assignee_id: member.id })}
                        >
                            <MemberAvatar member={member} className="size-5" />
                            <span className="truncate">{member.name}</span>
                        </DropdownMenuItem>
                    ))}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        onSelect={() => update({ assignee_id: null })}
                    >
                        <X /> Unassign
                    </DropdownMenuItem>
                </ActionMenu>

                <ActionMenu icon={<Flag />} label="Priority" disabled={saving}>
                    {priorities.map((priority) => (
                        <DropdownMenuItem
                            key={priority.value}
                            onSelect={() =>
                                update({ priority: priority.value })
                            }
                        >
                            <PriorityFlag priority={priority.value} />
                            {priority.label}
                        </DropdownMenuItem>
                    ))}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        onSelect={() => update({ priority: null })}
                    >
                        <X /> Clear
                    </DropdownMenuItem>
                </ActionMenu>

                <Button
                    variant="ghost"
                    size="sm"
                    aria-label="Delete"
                    className="text-red-600 hover:text-red-600 dark:text-red-400 dark:hover:text-red-400"
                    disabled={saving}
                    onClick={remove}
                >
                    <Trash2 /> <span className="hidden sm:inline">Delete</span>
                </Button>

                <Button
                    variant="ghost"
                    size="icon"
                    className="size-8"
                    aria-label="Clear selection"
                    onClick={clear}
                >
                    <X />
                </Button>
            </div>
        </div>
    );
}

function ActionMenu({
    icon,
    label,
    disabled,
    children,
}: {
    icon: ReactNode;
    label: string;
    disabled: boolean;
    children: ReactNode;
}) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="sm"
                    aria-label={label}
                    disabled={disabled}
                >
                    {icon} <span className="hidden sm:inline">{label}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="center"
                side="top"
                className="max-h-80 w-52 overflow-y-auto"
            >
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
