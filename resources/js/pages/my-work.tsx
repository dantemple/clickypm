import { Head, router, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    CheckCircle2,
    ChevronDown,
    Circle,
    CornerDownRight,
    ListChecks,
    Search,
} from 'lucide-react';
import { useState } from 'react';
import type { ContextType } from 'react';
import { EmptyState } from '@/components/empty-state';
import { ProjectContext } from '@/components/projects/project-context';
import {
    DateMenu,
    PriorityFlag,
    StatusBadge,
} from '@/components/tasks/pickers';
import { QuickTask } from '@/components/tasks/quick-task';
import { TaskSheet, type TaskDetailsData } from '@/components/tasks/task-sheet';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { usePersonalFilters } from '@/hooks/use-personal-filters';
import { useProjectLiveUpdates } from '@/lib/live-updates';
import { todayString, updateTask, updateSubtask } from '@/lib/tasks';
import { cn } from '@/lib/utils';
import { myWork } from '@/routes';
import type {
    PriorityOption,
    ProjectSummary,
    Status,
    Task,
    TaskDependency,
} from '@/types';

type Item = Pick<
    Task,
    | 'id'
    | 'project_id'
    | 'number'
    | 'status_id'
    | 'title'
    | 'priority'
    | 'due_date'
    | 'completed_at'
> & { subtask_id: number | null; parent: string | null };
type Work = {
    items: Item[];
    statuses: Record<number, Status[]>;
    priorities: PriorityOption[];
    completed: boolean;
};
type Panel = Omit<NonNullable<ContextType<typeof ProjectContext>>, 'openTask'> &
    TaskDetailsData & {
        openTaskId: number;
        tasks: Task[];
        requests: Task[];
        dependencies: TaskDependency[];
    };
type Filters = {
    project: string;
    priority: string;
    status: string;
    kind: string;
};
const defaults: Filters = { project: '', priority: '', status: '', kind: '' };
const buckets = ['Overdue', 'Today', 'Upcoming', 'No due date'];
function group(item: Item, today: string) {
    if (!item.due_date) return 'No due date';
    if (item.due_date < today) return 'Overdue';
    return item.due_date === today ? 'Today' : 'Upcoming';
}

export default function MyWork({
    work,
    panel,
}: {
    work: Work;
    panel: Panel | null;
}) {
    const { currentTeam, projects } = usePage().props;
    const [saved, save] = usePersonalFilters<Filters>('work');
    const [changes, setChanges] = useState<Filters | null>(null);
    const [search, setSearch] = useState('');
    const [limits, setLimits] = useState<Record<string, number>>({});
    const [period, setPeriod] = useState('');
    const today = todayString();
    const byId = new Map(projects.map((p) => [p.id, p]));
    const filters = { ...(changes ?? saved ?? defaults) };
    if (!byId.has(Number(filters.project))) filters.project = '';
    const statuses = Object.entries(work.statuses)
        .filter(([id]) => !filters.project || id === filters.project)
        .flatMap(([, options]) => options);
    const names = [...new Set(statuses.map((s) => s.name))];
    if (!names.includes(filters.status)) filters.status = '';
    const filtered = Object.values(filters).some(Boolean);
    const change = (field: keyof Filters, value: string) =>
        setChanges({ ...filters, [field]: value });
    const query = search.trim().toLowerCase();
    const items = work.items
        .filter((item) => {
            const p = byId.get(item.project_id);
            return (
                p &&
                (!filters.project || p.id === Number(filters.project)) &&
                (!filters.priority ||
                    (item.priority ?? 0) === Number(filters.priority)) &&
                (!filters.kind ||
                    (filters.kind === 'subtasks') === !!item.subtask_id) &&
                (!filters.status ||
                    work.statuses[p.id].some(
                        (s) =>
                            s.id === item.status_id &&
                            s.name === filters.status,
                    )) &&
                (!query ||
                    [
                        item.title,
                        item.parent,
                        p.name,
                        p.key + '-' + item.number,
                    ].some((t) => t?.toLowerCase().includes(query)))
            );
        })
        .sort((a, b) =>
            work.completed
                ? (b.completed_at ?? '').localeCompare(a.completed_at ?? '')
                : (a.due_date ?? '').localeCompare(b.due_date ?? '') ||
                  (a.priority ?? 5) - (b.priority ?? 5) ||
                  a.title.localeCompare(b.title),
        );
    const groups = (work.completed ? ['Recently completed'] : buckets).map(
        (name) => ({
            name,
            rows: items.filter(
                (i) => work.completed || group(i, today) === name,
            ),
        }),
    );
    const visible = groups.filter(
        (g) => !period || work.completed || g.name === period,
    );
    const navigate = (completed: boolean, task?: number) => {
        router.get(
            myWork.url(currentTeam!.slug),
            { ...(completed && { completed: 1 }), ...(task && { task }) },
            {
                preserveState: true,
                preserveScroll: true,
                replace: !!panel,
                only:
                    completed === work.completed
                        ? ['panel']
                        : ['work', 'panel'],
            },
        );
    };
    const selectTask = (id?: number) => navigate(work.completed, id);
    const clear = () => {
        setChanges(defaults);
        setSearch('');
        setPeriod('');
    };
    const selectClass =
        'h-8 max-w-full min-w-0 rounded-md border bg-background px-2 text-sm';
    return (
        <>
            <Head title="My Work" />
            <div className="mx-auto w-full max-w-6xl space-y-5 p-4 md:p-7">
                <div className="flex items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            My Work
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Tasks and subtasks assigned to you in{' '}
                            {currentTeam?.name}
                        </p>
                    </div>
                    <QuickTask toolbar projectId={Number(filters.project)} />
                </div>
                <div className="flex flex-wrap items-center gap-1 border-b pb-3">
                    {['', ...(!work.completed ? buckets : [])].map((name) => (
                        <Button
                            key={name}
                            size="sm"
                            variant={
                                !work.completed && period === name
                                    ? 'secondary'
                                    : 'ghost'
                            }
                            aria-pressed={!work.completed && period === name}
                            onClick={() => {
                                setPeriod(name);
                                if (work.completed) navigate(false);
                            }}
                        >
                            {name || 'All open'}
                            {!work.completed && (
                                <span
                                    className={cn(
                                        'text-xs text-muted-foreground tabular-nums',
                                        name === 'Overdue' &&
                                            'text-red-600 dark:text-red-400',
                                    )}
                                >
                                    {name
                                        ? groups.find((g) => g.name === name)
                                              ?.rows.length
                                        : items.length}
                                </span>
                            )}
                        </Button>
                    ))}
                    <Button
                        size="sm"
                        variant={work.completed ? 'secondary' : 'ghost'}
                        aria-pressed={work.completed}
                        onClick={() => {
                            setPeriod('');
                            navigate(true);
                        }}
                    >
                        <CheckCircle2 />
                        Completed
                    </Button>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative min-w-40 flex-1">
                        <Search className="absolute top-2 left-2 size-4 text-muted-foreground" />
                        <Input
                            type="search"
                            aria-label="Search my work"
                            placeholder="Search my work"
                            className="h-8 pl-8"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                    <select
                        aria-label="Project filter"
                        className={selectClass}
                        value={filters.project}
                        onChange={(e) => change('project', e.target.value)}
                    >
                        <option value="">All projects</option>
                        {projects.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label="Status filter"
                        className={selectClass}
                        value={filters.status}
                        onChange={(e) => change('status', e.target.value)}
                    >
                        <option value="">All statuses</option>
                        {names.map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                    <select
                        aria-label="Priority filter"
                        className={selectClass}
                        value={filters.priority}
                        onChange={(e) => change('priority', e.target.value)}
                    >
                        <option value="">All priorities</option>
                        {work.priorities.map((p) => (
                            <option key={p.value} value={p.value}>
                                {p.label}
                            </option>
                        ))}
                        <option value="0">No priority</option>
                    </select>
                    <select
                        aria-label="Item type"
                        className={selectClass}
                        value={filters.kind}
                        onChange={(e) => change('kind', e.target.value)}
                    >
                        <option value="">All types</option>
                        <option value="tasks">Tasks</option>
                        <option value="subtasks">Subtasks</option>
                    </select>
                    {(filtered || saved) && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="sm" variant="outline">
                                    {saved ? 'My filters' : 'Save filters'}
                                    <ChevronDown />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent>
                                {filtered && (
                                    <DropdownMenuItem
                                        onSelect={() => save(filters)}
                                    >
                                        Save filters on this browser
                                    </DropdownMenuItem>
                                )}
                                {saved && (
                                    <>
                                        <DropdownMenuItem
                                            onSelect={() => setChanges(null)}
                                        >
                                            Apply saved filters
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onSelect={() => {
                                                if (save(null))
                                                    setChanges(null);
                                            }}
                                        >
                                            Remove saved filters
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                    {(filtered || query) && (
                        <Button size="sm" variant="ghost" onClick={clear}>
                            Clear
                        </Button>
                    )}
                </div>
                {work.completed && (
                    <p className="text-xs text-muted-foreground">
                        Showing your last 100 completed tasks and 100 completed
                        subtasks.
                    </p>
                )}
                {filters.kind !== 'tasks' &&
                    work.items.some((i) => i.subtask_id) && (
                        <p className="text-xs text-muted-foreground">
                            Subtasks use their parent’s status and priority.
                        </p>
                    )}
                {!visible.some((g) => g.rows.length) && (
                    <EmptyState
                        icon={ListChecks}
                        title={
                            filtered || query
                                ? 'No matching work'
                                : period
                                  ? 'Nothing in this group'
                                  : work.completed
                                    ? 'No completed work'
                                    : 'You’re all caught up'
                        }
                        description={
                            filtered || query || period
                                ? 'Try showing all assignments.'
                                : 'Tasks and subtasks assigned to you will appear here.'
                        }
                    >
                        {(filtered || query || period) && (
                            <Button variant="outline" size="sm" onClick={clear}>
                                Clear filters
                            </Button>
                        )}
                    </EmptyState>
                )}
                {visible.map(
                    ({ name, rows }) =>
                        rows.length > 0 && (
                            <section key={name} className="space-y-2">
                                <h2
                                    className={cn(
                                        'flex items-center gap-2 text-sm font-semibold',
                                        name === 'Overdue' &&
                                            'text-red-600 dark:text-red-400',
                                    )}
                                >
                                    {name === 'Overdue' && (
                                        <CalendarClock className="size-4" />
                                    )}
                                    {name}
                                    <span className="text-xs font-normal text-muted-foreground">
                                        {rows.length}
                                    </span>
                                </h2>
                                <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                                    {rows
                                        .slice(0, limits[name] ?? 50)
                                        .map((item) => (
                                            <WorkRow
                                                key={
                                                    item.subtask_id
                                                        ? 's' + item.subtask_id
                                                        : 't' + item.id
                                                }
                                                item={item}
                                                project={byId.get(
                                                    item.project_id,
                                                )!}
                                                statuses={
                                                    work.statuses[
                                                        item.project_id
                                                    ]
                                                }
                                                priorities={work.priorities}
                                                open={() => selectTask(item.id)}
                                            />
                                        ))}
                                </ul>
                                {rows.length > (limits[name] ?? 50) && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setLimits((prev) => ({
                                                ...prev,
                                                [name]: (prev[name] ?? 50) + 50,
                                            }))
                                        }
                                    >
                                        Show more (
                                        {rows.length - (limits[name] ?? 50)}{' '}
                                        remaining)
                                    </Button>
                                )}
                            </section>
                        ),
                )}
            </div>
            {panel && <WorkPanel panel={panel} select={selectTask} />}
        </>
    );
}

function WorkPanel({
    panel,
    select,
}: {
    panel: Panel;
    select: (id?: number) => void;
}) {
    useProjectLiveUpdates(panel.project.id, panel.openTaskId);
    const tasks = [...panel.tasks, ...panel.requests];
    return (
        <ProjectContext.Provider
            value={{ ...panel, openTask: (t) => select(t.id) }}
        >
            <TaskSheet
                task={tasks.find((t) => t.id === panel.openTaskId) ?? null}
                tasks={tasks}
                dependencies={panel.dependencies}
                details={panel}
                onClose={() => select()}
            />
        </ProjectContext.Provider>
    );
}

function WorkRow({
    item,
    project,
    statuses,
    priorities,
    open,
}: {
    item: Item;
    project: ProjectSummary;
    statuses: Status[];
    priorities: PriorityOption[];
    open: () => void;
}) {
    const done = !!item.completed_at;
    const status = statuses.find((s) => s.id === item.status_id);
    const target = statuses.find((s) => s.is_done !== done);
    const sub = item.subtask_id;
    const toggle = () => {
        if (sub) updateSubtask(item, { id: sub }, { completed: !done });
        else if (target) updateTask(item, { status_id: target.id });
    };
    const priority =
        priorities.find((p) => p.value === item.priority)?.label ??
        'No priority';
    return (
        <li className="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 px-3 py-2.5 hover:bg-muted/30 sm:px-4 md:grid-cols-[auto_minmax(0,1fr)_8rem_2rem_7rem]">
            <button
                type="button"
                aria-label={(done ? 'Reopen ' : 'Complete ') + item.title}
                className="rounded-full p-1 text-muted-foreground hover:text-foreground"
                disabled={!sub && !target}
                onClick={toggle}
            >
                {done ? (
                    <CheckCircle2 className="size-5 text-emerald-600" />
                ) : (
                    <Circle className="size-5" />
                )}
            </button>
            <button type="button" onClick={open} className="min-w-0 text-left">
                <span
                    className={cn(
                        'line-clamp-2 text-sm font-medium wrap-anywhere hover:underline md:block md:truncate',
                        done && 'text-muted-foreground line-through',
                    )}
                >
                    {item.title}
                </span>
                <span className="flex items-center gap-1.5 text-xs text-muted-foreground">
                    <span
                        className="size-2 shrink-0 rounded-full"
                        style={{ backgroundColor: project.color }}
                    />
                    <span className="max-w-[70%] shrink-0 truncate">
                        {project.name} · {project.key}-{item.number}
                    </span>
                    {item.parent && (
                        <>
                            <CornerDownRight className="size-3 shrink-0" />
                            <span className="truncate">{item.parent}</span>
                        </>
                    )}
                </span>
            </button>
            {status && (
                <div className="col-start-2 max-w-full truncate md:col-auto">
                    {sub ? (
                        <StatusBadge status={status} />
                    ) : (
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                className="max-w-full"
                                aria-label={'Status of ' + item.title}
                            >
                                <StatusBadge status={status} />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent>
                                {statuses.map((s) => (
                                    <DropdownMenuItem
                                        key={s.id}
                                        onSelect={() =>
                                            updateTask(item, {
                                                status_id: s.id,
                                            })
                                        }
                                    >
                                        <StatusBadge status={s} />
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            )}
            <div className="col-start-3 row-start-1 justify-self-end md:col-auto md:row-auto md:justify-self-center">
                {sub ? (
                    <span title={'Parent priority · ' + priority}>
                        <PriorityFlag priority={item.priority} />
                    </span>
                ) : (
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            className="rounded p-1 hover:bg-muted"
                            aria-label={'Priority of ' + item.title}
                            title={priority}
                        >
                            <PriorityFlag priority={item.priority} />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent>
                            {priorities.map((p) => (
                                <DropdownMenuItem
                                    key={p.value}
                                    onSelect={() =>
                                        updateTask(item, { priority: p.value })
                                    }
                                >
                                    <PriorityFlag priority={p.value} />
                                    {p.label}
                                </DropdownMenuItem>
                            ))}
                            <DropdownMenuItem
                                onSelect={() =>
                                    updateTask(item, { priority: null })
                                }
                            >
                                No priority
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
            <div className="justify-self-end">
                <DateMenu
                    date={item.due_date}
                    label={'Due date for ' + item.title}
                    overdue={
                        !done &&
                        !!item.due_date &&
                        item.due_date < todayString()
                    }
                    onChange={(due_date) =>
                        sub
                            ? updateSubtask(item, { id: sub }, { due_date })
                            : updateTask(item, { due_date })
                    }
                />
            </div>
        </li>
    );
}

MyWork.layout = { breadcrumbs: [{ title: 'My Work', href: myWork() }] };
