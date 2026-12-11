import { usePage } from '@inertiajs/react';
import {
    CalendarDays,
    Flag,
    ListFilter,
    Tags,
    UserRound,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useProject } from '@/components/projects/project-context';
import { MemberAvatar, PriorityFlag } from '@/components/tasks/pickers';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { DUE_LABELS, NONE, countFilters } from '@/lib/filters';
import type { DueFilter, TaskFilters } from '@/types';

const ANY_DUE = 'any';

/** Add the id to the list, or take it out if it's already there. */
function toggled(list: number[], id: number): number[] {
    return list.includes(id)
        ? list.filter((item) => item !== id)
        : [...list, id];
}

/**
 * The toolbar's Filter button: narrow the view by assignee, priority, tag
 * and due date. The menu stays open while ticking, so several choices can
 * be made in one go.
 */
export function FilterMenu({
    filters,
    onChange,
}: {
    filters: Required<TaskFilters>;
    onChange: (filters: Required<TaskFilters>) => void;
}) {
    const { members, priorities, tags } = useProject();
    const userId = usePage().props.auth.user.id;
    const count = countFilters(filters);

    // You first, as "assigned to me" is the filter people reach for most.
    const people = [...members].sort(
        (a, b) => Number(b.id === userId) - Number(a.id === userId),
    );

    const clear = () =>
        onChange({ assignees: [], priorities: [], tags: [], due: null });

    return (
        <div className="flex items-center">
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant={count > 0 ? 'secondary' : 'outline'}
                        size="sm"
                        className={count > 0 ? 'rounded-r-none' : undefined}
                    >
                        <ListFilter /> Filter
                        {count > 0 && (
                            <span className="rounded-full bg-primary px-1.5 text-xs font-semibold text-primary-foreground">
                                {count}
                            </span>
                        )}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="w-48">
                    <FilterGroup
                        icon={<UserRound />}
                        label="Assignee"
                        count={filters.assignees.length}
                    >
                        {people.map((member) => (
                            <Choice
                                key={member.id}
                                checked={filters.assignees.includes(member.id)}
                                onToggle={() =>
                                    onChange({
                                        ...filters,
                                        assignees: toggled(
                                            filters.assignees,
                                            member.id,
                                        ),
                                    })
                                }
                            >
                                <MemberAvatar
                                    member={member}
                                    className="size-5"
                                />
                                <span className="truncate">
                                    {member.id === userId ? 'Me' : member.name}
                                </span>
                            </Choice>
                        ))}
                        <DropdownMenuSeparator />
                        <Choice
                            checked={filters.assignees.includes(NONE)}
                            onToggle={() =>
                                onChange({
                                    ...filters,
                                    assignees: toggled(filters.assignees, NONE),
                                })
                            }
                        >
                            <span className="text-muted-foreground">
                                Unassigned
                            </span>
                        </Choice>
                    </FilterGroup>

                    <FilterGroup
                        icon={<Flag />}
                        label="Priority"
                        count={filters.priorities.length}
                    >
                        {priorities.map((priority) => (
                            <Choice
                                key={priority.value}
                                checked={filters.priorities.includes(
                                    priority.value,
                                )}
                                onToggle={() =>
                                    onChange({
                                        ...filters,
                                        priorities: toggled(
                                            filters.priorities,
                                            priority.value,
                                        ),
                                    })
                                }
                            >
                                <PriorityFlag priority={priority.value} />
                                {priority.label}
                            </Choice>
                        ))}
                        <DropdownMenuSeparator />
                        <Choice
                            checked={filters.priorities.includes(NONE)}
                            onToggle={() =>
                                onChange({
                                    ...filters,
                                    priorities: toggled(
                                        filters.priorities,
                                        NONE,
                                    ),
                                })
                            }
                        >
                            <span className="text-muted-foreground">
                                No priority
                            </span>
                        </Choice>
                    </FilterGroup>

                    {tags.length > 0 && (
                        <FilterGroup
                            icon={<Tags />}
                            label="Tag"
                            count={filters.tags.length}
                        >
                            {tags.map((tag) => (
                                <Choice
                                    key={tag.id}
                                    checked={filters.tags.includes(tag.id)}
                                    onToggle={() =>
                                        onChange({
                                            ...filters,
                                            tags: toggled(filters.tags, tag.id),
                                        })
                                    }
                                >
                                    <span
                                        className="size-2.5 shrink-0 rounded-full"
                                        style={{ backgroundColor: tag.color }}
                                    />
                                    <span className="truncate">{tag.name}</span>
                                </Choice>
                            ))}
                        </FilterGroup>
                    )}

                    <FilterGroup
                        icon={<CalendarDays />}
                        label="Due date"
                        count={filters.due ? 1 : 0}
                    >
                        <DropdownMenuRadioGroup
                            value={filters.due ?? ANY_DUE}
                            onValueChange={(value) =>
                                onChange({
                                    ...filters,
                                    due:
                                        value === ANY_DUE
                                            ? null
                                            : (value as DueFilter),
                                })
                            }
                        >
                            <DropdownMenuRadioItem
                                value={ANY_DUE}
                                onSelect={(event) => event.preventDefault()}
                            >
                                Any time
                            </DropdownMenuRadioItem>
                            {(Object.keys(DUE_LABELS) as DueFilter[]).map(
                                (due) => (
                                    <DropdownMenuRadioItem
                                        key={due}
                                        value={due}
                                        onSelect={(event) =>
                                            event.preventDefault()
                                        }
                                    >
                                        {DUE_LABELS[due]}
                                    </DropdownMenuRadioItem>
                                ),
                            )}
                        </DropdownMenuRadioGroup>
                    </FilterGroup>

                    {count > 0 && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={clear}>
                                <X /> Clear filters
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            {count > 0 && (
                <Button
                    variant="secondary"
                    size="sm"
                    className="rounded-l-none border-l border-background px-2"
                    aria-label="Clear filters"
                    title="Clear filters"
                    onClick={clear}
                >
                    <X />
                </Button>
            )}
        </div>
    );
}

/** One kind of filter, opening its choices in a submenu. */
function FilterGroup({
    icon,
    label,
    count,
    children,
}: {
    icon: ReactNode;
    label: string;
    /** How many choices are ticked, shown beside the label. */
    count: number;
    children: ReactNode;
}) {
    return (
        <DropdownMenuSub>
            <DropdownMenuSubTrigger className="gap-2 [&_svg:not([class*='size-'])]:size-4 [&_svg:not([class*='text-'])]:text-muted-foreground">
                {icon}
                <span className="flex-1">{label}</span>
                {count > 0 && (
                    <span className="text-xs font-medium text-primary">
                        {count}
                    </span>
                )}
            </DropdownMenuSubTrigger>
            <DropdownMenuSubContent className="max-h-80 min-w-48 overflow-y-auto">
                {children}
            </DropdownMenuSubContent>
        </DropdownMenuSub>
    );
}

function Choice({
    checked,
    onToggle,
    children,
}: {
    checked: boolean;
    onToggle: () => void;
    children: ReactNode;
}) {
    return (
        <DropdownMenuCheckboxItem
            checked={checked}
            onCheckedChange={onToggle}
            // Ticking one shouldn't close the menu.
            onSelect={(event) => event.preventDefault()}
        >
            {children}
        </DropdownMenuCheckboxItem>
    );
}
