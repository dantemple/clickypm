import {
    ArrowDownToLine,
    Check,
    Copy,
    ClipboardCheck,
    GitBranch,
    Hash,
    Inbox,
    Link2,
    MoreHorizontal,
    Paperclip,
    Plus,
    Trash2,
} from 'lucide-react';
import { Link, usePage } from '@inertiajs/react';
import { Fragment, lazy, Suspense, useRef, useState } from 'react';
import { toast } from 'sonner';
import { CustomFieldInput } from '@/components/custom-fields/custom-field-input';
import { DuplicateDialog } from '@/components/projects/duplicate-dialog';
import { useProject } from '@/components/projects/project-context';
import {
    AssigneePicker,
    DueDateButton,
    DueDatePicker,
    PriorityPicker,
    StatusPicker,
} from '@/components/tasks/pickers';
import { DeclineRequest } from '@/components/tasks/requests-inbox';
import { TagPicker } from '@/components/tasks/tag-picker';
import {
    TaskAttachments,
    useAttachmentUpload,
} from '@/components/tasks/task-attachments';
import { TaskDependencies } from '@/components/tasks/task-dependencies';
import { TaskGitHubLinks } from '@/components/tasks/task-github-links';
import { TaskSubtasks } from '@/components/tasks/task-subtasks';
import { CommentForm, TaskTimeline } from '@/components/tasks/task-timeline';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Skeleton } from '@/components/ui/skeleton';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useClipboard } from '@/hooks/use-clipboard';
import { useSyncedDraft } from '@/hooks/use-synced-draft';
import {
    acceptTask,
    branchName,
    deleteTask,
    formatDateTime,
    formatDue,
    taskKey,
    updateTask,
} from '@/lib/tasks';
import { cn } from '@/lib/utils';
import { show as showProject } from '@/routes/projects';
import type {
    Activity,
    Attachment,
    Comment,
    GitHubLink,
    Subtask,
    Task,
    TaskDependency,
    TaskApproval,
    SourceComment,
} from '@/types';

const ApprovalPanel = lazy(() => import('@/components/tasks/approval-panel'));

/** The open task's extra data, loaded from the server alongside ?task=. */
export type TaskDetailsData = {
    approval?: TaskApproval | null;
    sourceComment?: SourceComment | null;
    renewalDocument?: { name: string; url: string } | null;
    comments: Comment[];
    subtasks: Subtask[];
    attachments: Attachment[];
    activity: Activity[];
    githubLinks: GitHubLink[];
};

export function TaskSheet({
    task,
    tasks = [],
    dependencies = [],
    details,
    loading = false,
    onClose,
}: {
    task: Task | null;
    /** The project's tasks and links, for the Dependencies section. */
    tasks?: Task[];
    dependencies?: TaskDependency[];
    details: TaskDetailsData;
    /** The open task's comments and history are still on their way. */
    loading?: boolean;
    onClose: () => void;
}) {
    // Files stay in this project page's memory while a task is closed.
    const imageDrafts = useRef(
        new Map<string, { files: File[]; internal: boolean }>(),
    );

    return (
        <Sheet open={!!task} onOpenChange={(open) => !open && onClose()}>
            <SheetContent className="w-full gap-0 overflow-hidden sm:max-w-xl">
                {task && (
                    <TaskDetails
                        key={task.id}
                        imageDrafts={imageDrafts}
                        task={task}
                        tasks={tasks}
                        dependencies={dependencies}
                        details={details}
                        loading={loading}
                        onClose={onClose}
                    />
                )}
            </SheetContent>
        </Sheet>
    );
}

/**
 * The panel is a header, a scrolling body and the comment box pinned at the
 * bottom. Sections only appear once they have something in them; the add
 * row at the end of the body is where empty ones start.
 */
function TaskDetails({
    imageDrafts,
    task,
    tasks,
    dependencies,
    details,
    loading,
    onClose,
}: {
    task: Task;
    tasks: Task[];
    imageDrafts: React.RefObject<
        Map<string, { files: File[]; internal: boolean }>
    >;
    dependencies: TaskDependency[];
    details: TaskDetailsData;
    loading: boolean;
    onClose: () => void;
}) {
    const { project, canEdit, customFields } = useProject();
    const features = usePage().props.currentTeam?.features;
    const ganttEnabled = !!features?.gantt;
    const githubEnabled = !!features?.github;
    const approvalsEnabled =
        !!features?.approvals &&
        !task.needs_triage &&
        !project.hidden_from_clients;
    const [requesting, setRequesting] = useState(false);
    const [duplicating, setDuplicating] = useState(false);
    const source = details.sourceComment;
    const clientFields = customFields.filter(
        (field) =>
            task.custom_fields[field.id] != null &&
            task.custom_fields[field.id] !== '',
    );
    const [, copy] = useClipboard();
    const upload = useAttachmentUpload(task);
    const [addingSubtask, setAddingSubtask] = useState(false);
    const [addingDependency, setAddingDependency] = useState(false);
    // Follows other people's edits, except while you're typing in it.
    const {
        draft: title,
        setDraft: setTitle,
        focusProps: titleFocus,
    } = useSyncedDraft(task.title);

    const showSubtasks = details.subtasks.length > 0 || addingSubtask;
    const linked = dependencies.some(
        (d) => d.successor_id === task.id || d.predecessor_id === task.id,
    );
    const showDependencies = ganttEnabled && (linked || addingDependency);
    const showAttachments =
        details.attachments.length > 0 || upload.progress !== null;

    const saveTitle = () => {
        const trimmed = title.trim();

        if (trimmed === '') {
            setTitle(task.title);
        } else if (trimmed !== task.title) {
            updateTask(task, { title: trimmed });
        }
    };

    const remove = (message: string) =>
        deleteTask(task, { message, onSuccess: onClose });

    const copyLink = async () => {
        const path = showProject.url(
            { project: project.id },
            { query: { task: task.id } },
        );

        if (await copy(`${window.location.origin}${path}`)) {
            toast.success('Link copied');
        } else {
            toast.error('Could not copy the link');
        }
    };

    const copyKey = async () => {
        if (await copy(taskKey(project.key, task))) {
            toast.success('Key copied');
        } else {
            toast.error('Could not copy the key');
        }
    };

    const copyBranchName = async () => {
        if (await copy(branchName(project.key, task))) {
            toast.success('Branch name copied');
        } else {
            toast.error('Could not copy the branch name');
        }
    };

    return (
        <>
            <SheetHeader className="gap-1 border-b pr-20">
                <SheetDescription className="flex items-center gap-2 text-xs">
                    <span
                        className="size-2.5 rounded-sm"
                        style={{ backgroundColor: project.color }}
                    />
                    {project.name}
                    <span className="font-mono text-muted-foreground">
                        {taskKey(project.key, task)}
                    </span>
                </SheetDescription>
                <SheetTitle className={canEdit ? 'sr-only' : 'text-xl'}>
                    {task.title}
                </SheetTitle>
                {canEdit && (
                    <textarea
                        value={title}
                        rows={1}
                        aria-label="Task name"
                        className="field-sizing-content resize-none bg-transparent text-xl font-semibold outline-none"
                        onChange={(event) => setTitle(event.target.value)}
                        onFocus={titleFocus.onFocus}
                        onBlur={() => {
                            titleFocus.onBlur();
                            saveTitle();
                        }}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                event.currentTarget.blur();
                            }
                        }}
                    />
                )}
                <p className="text-xs text-muted-foreground">
                    Created {formatDateTime(task.created_at)}
                    {task.created_by && ` by ${task.created_by.name}`}
                    {task.completed_at &&
                        ` · Completed ${formatDateTime(task.completed_at)}`}
                </p>
            </SheetHeader>

            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Task actions"
                        className="absolute top-2.5 right-10 size-7"
                    >
                        <MoreHorizontal />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={copyLink}>
                        <Link2 /> Copy link
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={copyKey}>
                        <Hash /> Copy key
                    </DropdownMenuItem>
                    {githubEnabled && (
                        <DropdownMenuItem onSelect={copyBranchName}>
                            <GitBranch /> Copy branch name
                        </DropdownMenuItem>
                    )}
                    {canEdit && !task.needs_triage && (
                        <>
                            <DropdownMenuSeparator />
                            {approvalsEnabled &&
                                !loading &&
                                details.approval?.state !== 'pending' && (
                                    <DropdownMenuItem
                                        onSelect={() => setRequesting(true)}
                                    >
                                        <ClipboardCheck /> Request approval
                                    </DropdownMenuItem>
                                )}
                            <DropdownMenuItem
                                onSelect={() => setDuplicating(true)}
                            >
                                <Copy /> Duplicate task
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={() =>
                                    remove('Task moved to the trash')
                                }
                            >
                                <Trash2 /> Delete
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            {duplicating && (
                <DuplicateDialog
                    project={project}
                    task={task}
                    onClose={() => setDuplicating(false)}
                />
            )}

            <div
                className={cn(
                    'flex flex-1 flex-col overflow-y-auto transition-colors',
                    upload.dragging &&
                        'bg-primary/5 ring-2 ring-primary/40 ring-inset',
                )}
                {...upload.dragProps}
            >
                {task.needs_triage && (
                    <div className="flex flex-wrap items-center gap-3 border-b bg-amber-50 px-4 py-3 text-sm dark:bg-amber-500/10">
                        <Inbox className="size-4 text-amber-600" />
                        <span className="min-w-0 flex-1 wrap-anywhere">
                            {task.declined_at ? (
                                <>
                                    Request declined{' '}
                                    {formatDateTime(task.declined_at)}
                                    {task.decline_reason && (
                                        <span className="mt-1 block whitespace-pre-wrap">
                                            {task.decline_reason}
                                        </span>
                                    )}
                                </>
                            ) : canEdit ? (
                                `Client request from ${task.created_by?.name ?? 'a client'} — not on the project yet.`
                            ) : (
                                'Awaiting review by the team.'
                            )}
                        </span>
                        {canEdit && (
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    onClick={() => acceptTask(task)}
                                >
                                    <Check /> Accept
                                </Button>
                                {!task.declined_at && (
                                    <DeclineRequest task={task} />
                                )}
                            </div>
                        )}
                    </div>
                )}

                {canEdit && details.renewalDocument && (
                    <a
                        className="border-b px-4 py-3 text-sm wrap-anywhere hover:underline"
                        href={details.renewalDocument.url}
                    >
                        Renewal document · {details.renewalDocument.name}
                    </a>
                )}
                {source && (
                    <Link
                        className="border-b px-4 py-2 text-xs text-muted-foreground hover:underline"
                        href={showProject.url(
                            { project: project.id },
                            {
                                query: {
                                    task: source.task_id,
                                    comment: source.id,
                                },
                            },
                        )}
                    >
                        From{' '}
                        {source.author
                            ? source.author + '’s comment'
                            : 'original comment'}{' '}
                        ↗
                    </Link>
                )}
                {approvalsEnabled && (requesting || details.approval) && (
                    <Suspense fallback={null}>
                        <ApprovalPanel
                            key={details.approval?.id ?? 'new'}
                            task={task}
                            approval={details.approval}
                            requesting={requesting}
                            onClose={() => setRequesting(false)}
                        />
                    </Suspense>
                )}
                {!canEdit ? (
                    !task.needs_triage && (
                        <div className="space-y-2 px-4 py-3 text-sm">
                            <div className="flex flex-wrap items-center gap-3">
                                <StatusPicker task={task} />
                                {task.due_date && (
                                    <span className="text-muted-foreground">
                                        Due {formatDue(task.due_date)}
                                    </span>
                                )}
                                {task.assignee_id && (
                                    <AssigneePicker task={task} showName />
                                )}
                            </div>
                            {clientFields.map((field) => (
                                <div
                                    key={field.id}
                                    className="flex items-center gap-3"
                                >
                                    <span className="text-muted-foreground">
                                        {field.name}
                                    </span>
                                    <CustomFieldInput
                                        task={task}
                                        field={field}
                                    />
                                </div>
                            ))}
                        </div>
                    )
                ) : (
                    <dl className="grid grid-cols-[6.5rem_minmax(0,1fr)] items-center gap-x-4 gap-y-1.5 px-4 py-3 text-sm">
                        <dt className="text-muted-foreground">Status</dt>
                        <dd>
                            <StatusPicker task={task} />
                        </dd>

                        <dt className="text-muted-foreground">Assignee</dt>
                        <dd>
                            <AssigneePicker task={task} showName />
                        </dd>

                        <dt className="text-muted-foreground">Priority</dt>
                        <dd>
                            <PriorityPicker task={task} showLabel />
                        </dd>

                        <dt className="text-muted-foreground">Due date</dt>
                        <dd>
                            <DueDatePicker task={task} placeholder="Empty" />
                        </dd>

                        <dt className="self-start pt-0.5 text-muted-foreground">
                            Tags
                        </dt>
                        <dd className="min-w-0">
                            <TagPicker task={task} />
                        </dd>

                        {ganttEnabled && (
                            <>
                                <dt className="text-muted-foreground">
                                    Start date
                                </dt>
                                <dd>
                                    <DueDateButton
                                        date={task.start_date}
                                        overdue={false}
                                        label="Start date"
                                        placeholder="Empty"
                                        onChange={(date) =>
                                            updateTask(task, {
                                                start_date: date,
                                            })
                                        }
                                    />
                                </dd>

                                <dt className="text-muted-foreground">
                                    Milestone
                                </dt>
                                <dd>
                                    <Checkbox
                                        aria-label="Milestone"
                                        checked={task.is_milestone}
                                        disabled={!canEdit}
                                        onCheckedChange={(checked) =>
                                            updateTask(task, {
                                                is_milestone: checked === true,
                                            })
                                        }
                                    />
                                </dd>

                                <dt className="text-muted-foreground">
                                    Progress
                                </dt>
                                <dd>
                                    <ProgressInput task={task} />
                                </dd>
                            </>
                        )}

                        {customFields.map((field) => (
                            <Fragment key={field.id}>
                                <dt
                                    className="truncate text-muted-foreground"
                                    title={field.name}
                                >
                                    {field.name}
                                </dt>
                                <dd className="min-w-0">
                                    <CustomFieldInput
                                        task={task}
                                        field={field}
                                    />
                                </dd>
                            </Fragment>
                        ))}
                    </dl>
                )}

                {(canEdit ||
                    (task.description && task.description !== task.title)) && (
                    <Description task={task} />
                )}

                {canEdit && showDependencies && (
                    <TaskDependencies
                        task={task}
                        tasks={tasks}
                        dependencies={dependencies}
                        autoFocus={addingDependency}
                    />
                )}

                {canEdit && githubEnabled && details.githubLinks.length > 0 && (
                    <TaskGitHubLinks links={details.githubLinks} />
                )}

                {showSubtasks && (
                    <TaskSubtasks
                        task={task}
                        subtasks={details.subtasks}
                        autoFocus={addingSubtask}
                    />
                )}

                {showAttachments && (
                    <TaskAttachments
                        task={task}
                        attachments={details.attachments}
                        progress={upload.progress}
                    />
                )}

                <div className="flex flex-wrap gap-1 border-t px-3 py-2">
                    {ganttEnabled && canEdit && !showDependencies && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground"
                            onClick={() => setAddingDependency(true)}
                        >
                            <ArrowDownToLine /> Dependency
                        </Button>
                    )}
                    {canEdit && !showSubtasks && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground"
                            onClick={() => setAddingSubtask(true)}
                        >
                            <Plus /> Subtask
                        </Button>
                    )}
                    <Button
                        variant="ghost"
                        size="sm"
                        className="text-muted-foreground"
                        disabled={upload.progress !== null}
                        onClick={upload.openPicker}
                    >
                        <Paperclip /> Attach file
                    </Button>
                    {upload.input}
                </div>

                {loading ? (
                    <TimelineSkeleton />
                ) : (
                    <TaskTimeline
                        task={task}
                        comments={details.comments}
                        activity={details.activity}
                    />
                )}
            </div>

            <div className="border-t bg-background p-3">
                <CommentForm task={task} imageDrafts={imageDrafts} />
            </div>
        </>
    );
}

/** Reads as text; click to edit, blur to save. */
function Description({ task }: { task: Task }) {
    const { canEdit } = useProject();
    const [editing, setEditing] = useState(false);
    const {
        draft: description,
        setDraft: setDescription,
        focusProps,
    } = useSyncedDraft(task.description ?? '');

    const save = () => {
        if (description !== (task.description ?? '')) {
            updateTask(task, { description: description || null });
        }
    };

    return (
        <section className="flex flex-col gap-1 border-t px-4 py-3">
            <h3 className="text-sm font-medium">Description</h3>

            {!canEdit ? (
                <p className="text-sm whitespace-pre-wrap">
                    {task.description || (
                        <span className="text-muted-foreground">
                            No description.
                        </span>
                    )}
                </p>
            ) : editing ? (
                <textarea
                    autoFocus
                    value={description}
                    aria-label="Description"
                    placeholder="Add more detail…"
                    className="field-sizing-content min-h-24 resize-y rounded-md border bg-transparent p-2 text-sm outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    onChange={(event) => setDescription(event.target.value)}
                    onFocus={focusProps.onFocus}
                    onBlur={() => {
                        focusProps.onBlur();
                        save();
                        setEditing(false);
                    }}
                />
            ) : (
                <button
                    type="button"
                    className="-mx-2 rounded-md px-2 py-1 text-left text-sm whitespace-pre-wrap hover:bg-muted/50"
                    onClick={() => setEditing(true)}
                >
                    {task.description || (
                        <span className="text-muted-foreground">
                            Add a description…
                        </span>
                    )}
                </button>
            )}
        </section>
    );
}

/** A 0 to 100 slider; done tasks read 100 and can't be changed. */
function ProgressInput({ task }: { task: Task }) {
    const { canEdit } = useProject();
    const value = task.completed_at ? 100 : task.progress;
    const { draft, setDraft, focusProps } = useSyncedDraft(String(value));
    const committed = useRef(value);

    const commit = () => {
        const next = Number(draft);

        if (!task.completed_at && next !== committed.current) {
            committed.current = next;
            updateTask(task, { progress: next });
        }
    };

    if (!canEdit) {
        return <span className="text-sm">{value}%</span>;
    }

    return (
        <span className="flex items-center gap-3">
            <input
                type="range"
                min={0}
                max={100}
                step={5}
                value={draft}
                disabled={!!task.completed_at}
                aria-label="Progress"
                className="h-1.5 w-40 accent-primary disabled:opacity-50"
                onChange={(event) => setDraft(event.target.value)}
                onFocus={focusProps.onFocus}
                onBlur={() => {
                    focusProps.onBlur();
                    commit();
                }}
                onPointerUp={commit}
                onKeyUp={commit}
            />
            <span className="w-10 text-sm tabular-nums">{draft}%</span>
        </span>
    );
}

/** Stands in for the comments and history while they load. */
function TimelineSkeleton() {
    return (
        <div
            role="status"
            aria-label="Loading comments and activity"
            className="space-y-5 px-4 py-4"
        >
            {['w-3/4', 'w-1/2', 'w-2/3'].map((width) => (
                <div key={width} className="flex items-start gap-3">
                    <Skeleton className="size-7 shrink-0 rounded-full" />
                    <div className="flex-1 space-y-2">
                        <Skeleton className="h-3.5 w-1/3" />
                        <Skeleton className={cn('h-3.5', width)} />
                    </div>
                </div>
            ))}
        </div>
    );
}
