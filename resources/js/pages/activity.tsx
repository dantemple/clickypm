import { Head, InfiniteScroll, Link, router } from '@inertiajs/react';
import { Activity as ActivityIcon, ArrowUp, Lock, SearchX } from 'lucide-react';
import type { ReactNode } from 'react';
import { EmptyState } from '@/components/empty-state';
import { MemberAvatar, StatusBadge } from '@/components/tasks/pickers';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { formatDue, taskKey } from '@/lib/tasks';
import { activity } from '@/routes';
import { show as showProject } from '@/routes/projects';
import type { ProjectSummary } from '@/types';

type FeedTask = { id: number; number: number; title: string };

type FeedEntry = {
    id: string;
    /** A task history type, or "comment". */
    type: string;
    data: Record<string, unknown>;
    comment: { id: number; excerpt: string; isInternal: boolean } | null;
    user: { id: number; name: string; avatar: string | null } | null;
    project: ProjectSummary;
    /** The first few tasks it happened to; tasksCount has the total. */
    tasks: FeedTask[];
    tasksCount: number;
    changesCount: number;
    createdAt: string;
};

type Filters = {
    project: number | null;
    user: number | null;
    type: string | null;
};

type Props = {
    feed: { data: FeedEntry[] };
    /** The newest entry's id, kept live to spot when there's more to see. */
    newestActivity: string | null;
    filters: Filters;
    projectOptions: ProjectSummary[];
    members: { id: number; name: string; avatar: string | null }[];
    types: { value: string; label: string }[];
};

const ANY = 'any';

export default function ActivityFeed({
    feed,
    newestActivity,
    filters,
    projectOptions,
    members,
    types,
}: Props) {
    const entries = feed.data;
    const filtered = Object.values(filters).some((value) => value !== null);
    const hasNew =
        newestActivity !== null &&
        // Not just an older entry that's now on top, as the newest was deleted.
        !entries.some((entry) => entry.id === newestActivity);

    const load = (next: Filters) =>
        router.get(
            activity.url(undefined, {
                query: {
                    project: next.project ?? undefined,
                    user: next.user ?? undefined,
                    type: next.type ?? undefined,
                },
            }),
            {},
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title="Activity" />

            <div className="flex w-full max-w-4xl flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold">Activity</h1>
                    <p className="text-sm text-muted-foreground">
                        What’s been happening across your projects.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2">
                    <FilterSelect
                        label="Project"
                        any="All projects"
                        value={filters.project?.toString() ?? null}
                        onChange={(value) =>
                            load({
                                ...filters,
                                project: value ? Number(value) : null,
                            })
                        }
                        options={projectOptions.map((project) => ({
                            value: String(project.id),
                            label: (
                                <>
                                    <span
                                        className="size-2.5 shrink-0 rounded-sm"
                                        style={{
                                            backgroundColor: project.color,
                                        }}
                                    />
                                    <span className="truncate">
                                        {project.name}
                                    </span>
                                </>
                            ),
                        }))}
                    />
                    <FilterSelect
                        label="Person"
                        any="Everyone"
                        value={filters.user?.toString() ?? null}
                        onChange={(value) =>
                            load({
                                ...filters,
                                user: value ? Number(value) : null,
                            })
                        }
                        options={members.map((member) => ({
                            value: String(member.id),
                            label: (
                                <>
                                    <MemberAvatar
                                        member={member}
                                        className="size-5"
                                    />
                                    <span className="truncate">
                                        {member.name}
                                    </span>
                                </>
                            ),
                        }))}
                    />
                    <FilterSelect
                        label="Type"
                        any="All activity"
                        value={filters.type}
                        onChange={(type) => load({ ...filters, type })}
                        options={types}
                    />
                </div>

                {hasNew && (
                    <Button
                        size="sm"
                        className="sticky top-4 z-10 self-center rounded-full shadow-lg"
                        onClick={() => load(filters)}
                    >
                        <ArrowUp /> New activity
                    </Button>
                )}

                {entries.length === 0 ? (
                    filtered ? (
                        <EmptyState
                            icon={SearchX}
                            title="Nothing matches these filters"
                            description="Try another project, person or type of activity."
                        >
                            <Button
                                variant="outline"
                                onClick={() =>
                                    load({
                                        project: null,
                                        user: null,
                                        type: null,
                                    })
                                }
                            >
                                Clear filters
                            </Button>
                        </EmptyState>
                    ) : (
                        <EmptyState
                            icon={ActivityIcon}
                            title="Nothing has happened yet"
                            description="New tasks, status changes and comments will show up here."
                        />
                    )
                ) : (
                    // One element, so the scroll markers don't add to the gap.
                    <div>
                        <InfiniteScroll
                            // Start afresh when the filters change or new
                            // activity is loaded.
                            key={`${JSON.stringify(filters)}${entries[0].id}`}
                            data="feed"
                            buffer={400}
                            preserveUrl
                            onlyNext
                            loading={
                                <div className="flex justify-center py-4">
                                    <Spinner />
                                </div>
                            }
                        >
                            <div className="flex flex-col gap-6">
                                {groupByDay(entries).map(([day, items]) => (
                                    <section key={day} className="space-y-2">
                                        <h2 className="text-sm font-semibold">
                                            {day}
                                        </h2>
                                        <ul className="divide-y overflow-hidden rounded-xl border">
                                            {items.map((entry) => (
                                                <FeedRow
                                                    key={entry.id}
                                                    entry={entry}
                                                />
                                            ))}
                                        </ul>
                                    </section>
                                ))}
                            </div>
                        </InfiniteScroll>
                    </div>
                )}
            </div>
        </>
    );
}

function FilterSelect({
    label,
    any,
    value,
    onChange,
    options,
}: {
    label: string;
    /** What the choice that doesn't filter is called. */
    any: string;
    value: string | null;
    onChange: (value: string | null) => void;
    options: { value: string; label: ReactNode }[];
}) {
    return (
        <Select
            value={value ?? ANY}
            onValueChange={(next) => onChange(next === ANY ? null : next)}
        >
            <SelectTrigger aria-label={label} className="w-full sm:w-52">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ANY}>{any}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        <span className="flex min-w-0 items-center gap-2">
                            {option.label}
                        </span>
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** The entries under a heading for each day, in the viewer's own timezone. */
function groupByDay(entries: FeedEntry[]): [string, FeedEntry[]][] {
    const days = new Map<string, FeedEntry[]>();

    entries.forEach((entry) => {
        const day = dayLabel(new Date(entry.createdAt));
        days.set(day, [...(days.get(day) ?? []), entry]);
    });

    return [...days];
}

function dayLabel(date: Date): string {
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);

    if (date.toDateString() === today.toDateString()) {
        return 'Today';
    }

    if (date.toDateString() === yesterday.toDateString()) {
        return 'Yesterday';
    }

    return date.toLocaleDateString('en-GB', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year:
            date.getFullYear() === today.getFullYear() ? undefined : 'numeric',
    });
}

function FeedRow({ entry }: { entry: FeedEntry }) {
    const { user, project, comment, tasks, tasksCount } = entry;
    const name = user?.name ?? text(entry.data.actor, 'Someone');

    return (
        <li className="flex gap-3 px-4 py-3 text-sm">
            <MemberAvatar
                member={{ name, avatar: user?.avatar ?? null }}
                className="mt-0.5 size-7"
            />
            <div className="min-w-0 flex-1 space-y-1">
                <p className="text-muted-foreground">
                    <span className="font-medium text-foreground">{name}</span>{' '}
                    {describe(entry)}
                </p>

                {tasksCount > 1 && (
                    <ul className="space-y-0.5">
                        {tasks.map((task) => (
                            <li key={task.id}>
                                <TaskLink entry={entry} task={task} />
                            </li>
                        ))}
                        {tasksCount > tasks.length && (
                            <li className="text-muted-foreground">
                                and {tasksCount - tasks.length} more
                            </li>
                        )}
                    </ul>
                )}

                {comment?.excerpt && (
                    <p className="line-clamp-2 break-words">
                        {comment.isInternal && (
                            <Lock className="mr-1 inline size-3 text-amber-700 dark:text-amber-400" />
                        )}
                        {comment.excerpt}
                    </p>
                )}

                <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                    <span
                        className="size-2 shrink-0 rounded-sm"
                        style={{ backgroundColor: project.color }}
                    />
                    <span className="truncate">{project.name}</span>
                    <span>·</span>
                    <time dateTime={entry.createdAt}>
                        {new Date(entry.createdAt).toLocaleTimeString('en-GB', {
                            hour: '2-digit',
                            minute: '2-digit',
                        })}
                    </time>
                </p>
            </div>
        </li>
    );
}

function TaskLink({ entry, task }: { entry: FeedEntry; task: FeedTask }) {
    return (
        <Link
            href={showProject.url(
                { project: entry.project.id },
                { query: { task: task.id, comment: entry.comment?.id } },
            )}
            className="font-medium break-words text-foreground hover:underline"
        >
            <span className="font-mono text-xs font-normal text-muted-foreground">
                {taskKey(entry.project.key, task)}
            </span>{' '}
            {task.title}
        </Link>
    );
}

/** Activity data is free-form JSON; only ever print strings from it. */
const text = (value: unknown, fallback = ''): string =>
    typeof value === 'string' ? value : fallback;

/** What the person did, to follow their name. */
function describe(entry: FeedEntry): ReactNode {
    const { type, data, comment, tasks, tasksCount, changesCount } = entry;
    // One task is named in the sentence; several are listed under it.
    const subject =
        tasksCount === 1 ? (
            <TaskLink entry={entry} task={tasks[0]} />
        ) : (
            `${tasksCount} tasks`
        );

    switch (type) {
        case 'comment':
            return comment?.isInternal ? (
                <>left an internal note on {subject}</>
            ) : (
                <>commented on {subject}</>
            );
        case 'status':
            return (
                <>
                    moved {subject} to {status(data.to)}
                </>
            );
        case 'created':
            return <>created {subject}</>;
        case 'requested':
            return <>requested {subject}</>;
        case 'accepted':
            return tasksCount === 1 ? (
                <>accepted the request {subject}</>
            ) : (
                `accepted ${tasksCount} requests`
            );
        case 'declined':
            return <>declined the request {subject}</>;
        case 'restored':
            return <>restored {subject} from the trash</>;
        case 'assigned':
            return (
                <>
                    assigned {subject} to {text(data.name, 'someone')}
                </>
            );
        case 'unassigned':
            return (
                <>
                    unassigned {text(data.name, 'someone')} from {subject}
                </>
            );
        case 'due_date':
            return data.to ? (
                <>
                    set the due date of {subject} to {formatDue(text(data.to))}
                </>
            ) : (
                <>removed the due date from {subject}</>
            );
        case 'attachment_added':
            return changesCount === 1 ? (
                <>
                    attached <q>{text(data.name)}</q> to {subject}
                </>
            ) : (
                <>
                    attached {changesCount} files to {subject}
                </>
            );
        case 'approval_requested':
            return (
                <>
                    asked {text(data.name, 'a client')} to approve {subject}
                </>
            );
        case 'approval_approved':
            return <>approved {subject}</>;
        case 'approval_changes':
            return (
                <>
                    requested changes to {subject}
                    {data.reason ? (
                        <>
                            : <q>{text(data.reason)}</q>
                        </>
                    ) : null}
                </>
            );
        default:
            return <>updated {subject}</>;
    }
}

function status(value: unknown): ReactNode {
    const status = value as { name: string; color: string } | null;

    return status ? (
        <StatusBadge
            status={status}
            className="mx-0.5 h-5 px-1.5 text-[10px]"
        />
    ) : (
        'a deleted status'
    );
}

ActivityFeed.layout = (props: { currentTeam?: { slug: string } | null }) => ({
    breadcrumbs: [
        {
            title: 'Activity',
            href: props.currentTeam ? activity(props.currentTeam.slug) : '/',
        },
    ],
});
