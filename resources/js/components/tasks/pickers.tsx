import {
    CalendarDays,
    Check,
    CircleCheck,
    Circle,
    Flag,
    UserPlus,
    X,
} from 'lucide-react';

import { useRef } from 'react';
import { useProject } from '@/components/projects/project-context';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useInitials } from '@/hooks/use-initials';
import { celebrateCompletion, useJustCompleted } from '@/lib/task-effects';
import {
    PRIORITY_COLORS,
    localDateString,
    formatDue,
    isOverdue,
    updateTask,
} from '@/lib/tasks';
import { cn } from '@/lib/utils';
import type { Member, Priority, Status, Task } from '@/types';

export function StatusBadge({
    status,
    className,
}: {
    status: Pick<Status, 'name' | 'color'>;
    className?: string;
}) {
    return (
        <span
            className={cn(
                'inline-flex h-6 items-center rounded px-2 text-[11px] font-semibold tracking-wide whitespace-nowrap text-white uppercase',
                className,
            )}
            style={{ backgroundColor: status.color }}
        >
            {status.name}
        </span>
    );
}

export function StatusPicker({
    task,
    className,
}: {
    task: Task;
    className?: string;
}) {
    const { statuses, canEdit } = useProject();
    const current = statuses.find((status) => status.id === task.status_id);

    if (!canEdit) {
        return current ? (
            <StatusBadge status={current} className={className} />
        ) : null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className={cn(
                    'rounded outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    className,
                )}
                onClick={(event) => event.stopPropagation()}
            >
                {current && <StatusBadge status={current} />}
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="w-48"
                onClick={(event) => event.stopPropagation()}
            >
                <DropdownMenuLabel className="text-xs text-muted-foreground">
                    Status
                </DropdownMenuLabel>
                {statuses.map((status) => (
                    <DropdownMenuItem
                        key={status.id}
                        onSelect={() =>
                            status.id !== task.status_id &&
                            updateTask(task, { status_id: status.id })
                        }
                    >
                        <span
                            className="size-2.5 rounded-full"
                            style={{ backgroundColor: status.color }}
                        />
                        {status.name}
                        {status.id === task.status_id && (
                            <Check className="ml-auto" />
                        )}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The round "complete" toggle in front of a task's title. */
export function StatusToggle({ task }: { task: Task }) {
    const { statuses, canEdit } = useProject();
    const current = statuses.find((status) => status.id === task.status_id);
    const target = statuses.find(
        (status) => status.is_done !== !!current?.is_done,
    );
    // Show the tick the moment it's clicked rather than once the save lands.
    const justCompleted = useJustCompleted(task.id);
    const done = !!current?.is_done || justCompleted;
    const shown = justCompleted && !current?.is_done ? target : current;

    const toggle = () => {
        if (!target) {
            return;
        }

        if (target.is_done) {
            celebrateCompletion(task.id);
        }

        updateTask(task, { status_id: target.id });
    };

    const Icon = done ? CircleCheck : Circle;

    if (!canEdit) {
        return (
            <Icon
                className="size-4 shrink-0"
                style={{ color: current?.color }}
                strokeWidth={done ? 2.5 : 2}
            />
        );
    }

    return (
        <button
            type="button"
            title={done ? 'Mark as not done' : 'Mark as done'}
            className="shrink-0 rounded-full outline-none focus-visible:ring-2 focus-visible:ring-ring"
            onClick={(event) => {
                event.stopPropagation();
                toggle();
            }}
        >
            <Icon
                className={cn('size-4', justCompleted && 'task-check-pop')}
                style={{ color: shown?.color }}
                strokeWidth={done ? 2.5 : 2}
            />
        </button>
    );
}

export function MemberAvatar({
    member,
    className,
}: {
    member: Pick<Member, 'name' | 'avatar'>;
    className?: string;
}) {
    const getInitials = useInitials();

    return (
        <Avatar className={cn('size-6', className)} title={member.name}>
            {member.avatar && (
                <AvatarImage src={member.avatar} alt={member.name} />
            )}
            <AvatarFallback className="bg-primary/10 text-[10px] font-semibold text-primary">
                {getInitials(member.name)}
            </AvatarFallback>
        </Avatar>
    );
}

export function AssigneePicker({
    task,
    showName = false,
}: {
    task: Task;
    showName?: boolean;
}) {
    return (
        <AssigneeMenu
            assigneeId={task.assignee_id}
            showName={showName}
            onChange={(assigneeId) =>
                updateTask(task, { assignee_id: assigneeId })
            }
        />
    );
}

/** Pick a workspace member (or nobody); used by tasks and subtasks. */
export function AssigneeMenu({
    assigneeId,
    onChange,
    showName = false,
    size = 'size-6',
}: {
    assigneeId: number | null;
    onChange: (assigneeId: number | null) => void;
    showName?: boolean;
    size?: string;
}) {
    const { members, canEdit } = useProject();
    const assignee = members.find((member) => member.id === assigneeId);

    if (!canEdit) {
        return assignee ? (
            <span className="flex items-center gap-2 text-sm">
                <MemberAvatar member={assignee} className={size} />
                {showName && <span className="truncate">{assignee.name}</span>}
            </span>
        ) : (
            showName && (
                <span className="text-sm text-muted-foreground">
                    Unassigned
                </span>
            )
        );
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex items-center gap-2 rounded text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                onClick={(event) => event.stopPropagation()}
            >
                {assignee ? (
                    <>
                        <MemberAvatar member={assignee} className={size} />
                        {showName && (
                            <span className="truncate">{assignee.name}</span>
                        )}
                    </>
                ) : (
                    <>
                        <span
                            className={cn(
                                'flex items-center justify-center rounded-full border border-dashed border-muted-foreground/50 text-muted-foreground',
                                size,
                            )}
                        >
                            <UserPlus className="size-3" />
                        </span>
                        {showName && (
                            <span className="text-muted-foreground">
                                Unassigned
                            </span>
                        )}
                    </>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="w-56"
                onClick={(event) => event.stopPropagation()}
            >
                <DropdownMenuLabel className="text-xs text-muted-foreground">
                    Assignee
                </DropdownMenuLabel>
                {members.map((member) => (
                    <DropdownMenuItem
                        key={member.id}
                        onSelect={() => onChange(member.id)}
                    >
                        <MemberAvatar member={member} className="size-5" />
                        <span className="truncate">{member.name}</span>
                        {member.id === assigneeId && (
                            <Check className="ml-auto" />
                        )}
                    </DropdownMenuItem>
                ))}
                {assignee && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => onChange(null)}>
                            <X /> Unassign
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

export function PriorityFlag({
    priority,
    className,
}: {
    priority: Priority | null;
    className?: string;
}) {
    return (
        <Flag
            className={cn('size-4', className)}
            style={{ color: priority ? PRIORITY_COLORS[priority] : undefined }}
            fill={priority ? PRIORITY_COLORS[priority] : 'none'}
        />
    );
}

export function PriorityPicker({
    task,
    showLabel = false,
}: {
    task: Task;
    showLabel?: boolean;
}) {
    const { priorities, canEdit } = useProject();
    const current = priorities.find((p) => p.value === task.priority);

    if (!canEdit) {
        return current || showLabel ? (
            <span
                className={cn(
                    'flex items-center gap-2 text-sm',
                    !current && 'text-muted-foreground/60',
                )}
            >
                <PriorityFlag priority={task.priority} />
                {current?.label ?? 'None'}
            </span>
        ) : null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className={cn(
                    'flex items-center gap-2 rounded text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    !current && 'text-muted-foreground/60',
                )}
                onClick={(event) => event.stopPropagation()}
            >
                <PriorityFlag priority={task.priority} />
                {(showLabel || current) && (
                    <span className={cn(!showLabel && 'hidden sm:inline')}>
                        {current?.label ?? 'None'}
                    </span>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="w-44"
                onClick={(event) => event.stopPropagation()}
            >
                <DropdownMenuLabel className="text-xs text-muted-foreground">
                    Priority
                </DropdownMenuLabel>
                {priorities.map((priority) => (
                    <DropdownMenuItem
                        key={priority.value}
                        onSelect={() =>
                            updateTask(task, { priority: priority.value })
                        }
                    >
                        <PriorityFlag priority={priority.value} />
                        {priority.label}
                        {priority.value === task.priority && (
                            <Check className="ml-auto" />
                        )}
                    </DropdownMenuItem>
                ))}
                {current && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() =>
                                updateTask(task, { priority: null })
                            }
                        >
                            <X /> Clear
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

export function DueDatePicker({
    task,
    placeholder,
}: {
    task: Task;
    placeholder?: string;
}) {
    return (
        <DueDateButton
            date={task.due_date}
            overdue={isOverdue(task)}
            placeholder={placeholder}
            onChange={(date) => updateTask(task, { due_date: date })}
        />
    );
}

/**
 * A calendar icon (plus the date, once set) that opens the due date
 * picker. Pass a placeholder to say something while there's no date.
 */
export function DueDateButton({
    date,
    overdue,
    onChange,
    label = 'Due date',
    placeholder,
}: {
    date: string | null;
    overdue: boolean;
    onChange: (date: string | null) => void;
    label?: string;
    placeholder?: string;
}) {
    const { canEdit } = useProject();

    if (!canEdit) {
        if (!date) {
            return placeholder ? (
                <span className="text-sm text-muted-foreground/60">
                    {placeholder}
                </span>
            ) : null;
        }

        return (
            <span
                className={cn(
                    'flex items-center gap-1.5 text-sm whitespace-nowrap',
                    overdue && 'text-red-500',
                )}
            >
                <CalendarDays className="size-4" />
                {formatDue(date)}
            </span>
        );
    }

    return (
        <DateMenu
            date={date}
            overdue={overdue}
            label={label}
            placeholder={placeholder}
            onChange={onChange}
        />
    );
}

export function DateMenu({
    date,
    overdue,
    onChange,
    label = 'Due date',
    placeholder = 'Set date',
}: {
    date: string | null;
    overdue: boolean;
    onChange: (date: string | null) => void;
    label?: string;
    placeholder?: string;
}) {
    const input = useRef<HTMLInputElement>(null);
    const day = new Date().getDay();
    const shortcuts = [
        ['Today', 0],
        ['Tomorrow', 1],
        ['Next Friday', (5 - day + 7) % 7 || 7],
        ['Next Monday', (1 - day + 7) % 7 || 7],
    ] as const;
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    aria-label={
                        label + ' · ' + (date ? formatDue(date) : placeholder)
                    }
                    className={cn(
                        'inline-flex items-center gap-1.5 rounded py-1 text-sm whitespace-nowrap hover:underline focus-visible:ring-2 focus-visible:ring-ring',
                        !date && 'text-muted-foreground',
                        overdue && 'text-red-500',
                    )}
                    onClick={(e) => e.stopPropagation()}
                >
                    <CalendarDays className="size-4" />
                    {date ? formatDue(date) : placeholder}
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                onClick={(e) => e.stopPropagation()}
            >
                {shortcuts.map(([name, days]) => {
                    const d = new Date();
                    d.setDate(d.getDate() + days);
                    const value = localDateString(d);
                    return (
                        <DropdownMenuItem
                            key={name}
                            onSelect={() => onChange(value)}
                        >
                            {name}
                            <span className="ml-auto pl-5 text-xs text-muted-foreground">
                                {d.toLocaleDateString('en-GB', {
                                    day: 'numeric',
                                    month: 'short',
                                })}
                            </span>
                        </DropdownMenuItem>
                    );
                })}
                <DropdownMenuSeparator />
                <input
                    type="date"
                    aria-label={label}
                    className="w-full rounded border bg-background p-2 text-sm"
                    ref={input}
                    defaultValue={date ?? ''}
                    onKeyDown={(e) => {
                        if (e.key !== 'Escape') e.stopPropagation();
                    }}
                />
                <DropdownMenuItem
                    onSelect={(e) => {
                        if (input.current?.value) onChange(input.current.value);
                        else {
                            e.preventDefault();
                            input.current?.focus();
                        }
                    }}
                >
                    <Check />
                    Apply date
                </DropdownMenuItem>
                {date && (
                    <DropdownMenuItem onSelect={() => onChange(null)}>
                        <X />
                        Clear date
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
