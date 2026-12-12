import { Link, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    ChevronUp,
    Lock,
    Pencil,
    Trash2,
    MoreHorizontal,
    ListPlus,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState, useRef } from 'react';
import { toast } from 'sonner';
import { CommentTaskDialog } from '@/components/tasks/comment-task-dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { show as showProject } from '@/routes/projects';
import { screenshot } from '@/routes/projects/tasks/comments';
import { useProject } from '@/components/projects/project-context';
import { MentionTextarea } from '@/components/tasks/mention-textarea';
import { MemberAvatar, StatusBadge } from '@/components/tasks/pickers';
import { TagBadge } from '@/components/tasks/tag-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { splitMentions, toBody, toDraft } from '@/lib/mentions';
import {
    addComment,
    deleteComment,
    formatDateTime,
    taskKey,
    formatDue,
    updateComment,
} from '@/lib/tasks';
import { cn } from '@/lib/utils';
import type { Activity, Comment, Member, Mention, Task } from '@/types';

type Entry =
    | { kind: 'comment'; at: string; comment: Comment }
    | { kind: 'activity'; at: string; activity: Activity };

/** The timeline as it's shown: comments, with the changes between them folded. */
type Item =
    | { kind: 'comment'; comment: Comment }
    | { kind: 'changes'; key: string; changes: Activity[] };

/**
 * The task's history: comments in the order they were posted, with the
 * changes made between them folded into one line each. The comment box
 * lives outside this, pinned to the bottom of the panel.
 */
export function TaskTimeline({
    task,
    comments,
    activity,
}: {
    task: Task;
    comments: Comment[];
    activity: Activity[];
}) {
    const [expanded, setExpanded] = useState<Set<string>>(new Set());

    const entries: Entry[] = [
        ...comments.map((comment) => ({
            kind: 'comment' as const,
            at: comment.created_at,
            comment,
        })),
        ...activity.map((item) => ({
            kind: 'activity' as const,
            at: item.created_at,
            activity: item,
        })),
    ].sort((a, b) => a.at.localeCompare(b.at));

    const items = entries.reduce<Item[]>((items, entry) => {
        const last = items.at(-1);

        if (entry.kind === 'comment') {
            items.push({ kind: 'comment', comment: entry.comment });
        } else if (last?.kind === 'changes') {
            last.changes.push(entry.activity);
        } else {
            items.push({
                kind: 'changes',
                key: `a${entry.activity.id}`,
                changes: [entry.activity],
            });
        }

        return items;
    }, []);

    const toggle = (key: string) =>
        setExpanded((current) => {
            const next = new Set(current);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });

    return (
        <section className="flex flex-col gap-3 border-t px-4 py-3">
            <h3 className="text-sm font-medium">
                Activity{' '}
                <span className="font-normal text-muted-foreground">
                    · {comments.length}{' '}
                    {comments.length === 1 ? 'comment' : 'comments'}
                </span>
            </h3>

            {comments.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    No comments yet.
                </p>
            )}

            <ul className="flex flex-col gap-2">
                {items.map((item) =>
                    item.kind === 'comment' ? (
                        <CommentItem
                            key={`c${item.comment.id}`}
                            task={task}
                            comment={item.comment}
                        />
                    ) : (
                        <ChangesItem
                            key={item.key}
                            changes={item.changes}
                            expanded={expanded.has(item.key)}
                            onToggle={() => toggle(item.key)}
                        />
                    ),
                )}
            </ul>
        </section>
    );
}

/** A run of changes between two comments, folded to one line until opened. */
function ChangesItem({
    changes,
    expanded,
    onToggle,
}: {
    changes: Activity[];
    expanded: boolean;
    onToggle: () => void;
}) {
    const Chevron = expanded ? ChevronUp : ChevronDown;
    const last = changes[changes.length - 1];

    return (
        <li className="flex flex-col gap-1">
            <button
                type="button"
                className="flex items-center gap-2 rounded px-2 py-0.5 text-left text-xs text-muted-foreground hover:text-foreground"
                onClick={onToggle}
            >
                <span className="size-1.5 shrink-0 rounded-full bg-muted-foreground/40" />
                {changes.length} {changes.length === 1 ? 'change' : 'changes'}
                <span className="whitespace-nowrap">
                    · {formatDateTime(last.created_at)}
                </span>
                <Chevron className="size-3.5" />
            </button>
            {expanded && (
                <ul className="flex flex-col gap-1">
                    {changes.map((activity) => (
                        <ActivityItem key={activity.id} activity={activity} />
                    ))}
                </ul>
            )}
        </li>
    );
}

function ActivityItem({ activity }: { activity: Activity }) {
    return (
        <li className="flex items-start gap-2 px-2 text-xs text-muted-foreground">
            <span className="mt-1.5 size-1.5 shrink-0 rounded-full bg-muted-foreground/40" />
            <span className="min-w-0 flex-1">
                <span className="font-medium text-foreground">
                    {activity.user?.name ??
                        text(activity.data.actor, 'Someone')}
                </span>{' '}
                {describeActivity(activity)}
                <span className="whitespace-nowrap">
                    {' '}
                    · {formatDateTime(activity.created_at)}
                </span>
            </span>
        </li>
    );
}

/** Activity data is free-form JSON; only ever print strings from it. */
const text = (value: unknown, fallback = ''): string =>
    typeof value === 'string' ? value : fallback;

const quote = (value: unknown) => (
    <q className="text-foreground">{text(value)}</q>
);

function describeActivity({ type, data }: Activity): ReactNode {
    const status = (value: unknown) => {
        const status = value as { name: string; color: string } | null;

        return status ? (
            <StatusBadge
                status={status}
                className="mx-0.5 h-5 px-1.5 text-[10px]"
            />
        ) : (
            'a deleted status'
        );
    };

    switch (type) {
        case 'approval_requested':
            return <>requested approval from {text(data.name)}</>;
        case 'approval_approved':
            return 'approved the task';
        case 'approval_changes':
            return <>requested changes — {quote(data.reason)}</>;
        case 'approval_reset':
            return 'cleared the current approval';
        case 'created':
            return 'created this task';
        case 'requested':
            return 'requested this task';
        case 'declined':
            return data.reason ? (
                <>declined the request with the reason {quote(data.reason)}</>
            ) : (
                'declined the request'
            );
        case 'accepted':
            return 'accepted the request';
        case 'restored':
            return 'restored this task from the trash';
        case 'status':
            return (
                <>
                    moved this from {status(data.from)} to {status(data.to)}
                </>
            );
        case 'assigned':
            return <>assigned this to {text(data.name, 'someone')}</>;
        case 'unassigned':
            return <>unassigned {text(data.name, 'someone')}</>;
        case 'priority':
            return data.to ? (
                <>set the priority to {text(data.to)}</>
            ) : (
                'cleared the priority'
            );
        case 'due_date':
            return data.to ? (
                <>set the due date to {formatDue(text(data.to))}</>
            ) : (
                'removed the due date'
            );
        case 'start_date':
            return data.to ? (
                <>set the start date to {formatDue(text(data.to))}</>
            ) : (
                'removed the start date'
            );
        case 'milestone':
            return 'made this a milestone';
        case 'not_milestone':
            return 'made this a normal task again';
        case 'progress':
            return (
                <>
                    set progress to {typeof data.to === 'number' ? data.to : 0}%
                </>
            );
        case 'blocked_by_added':
            return <>made this wait for {quote(data.title)}</>;
        case 'blocked_by_removed':
            return <>stopped this waiting for {quote(data.title)}</>;
        case 'blocks_added':
            return <>made {quote(data.title)} wait for this</>;
        case 'blocks_removed':
            return <>stopped {quote(data.title)} waiting for this</>;
        case 'renamed':
            return <>renamed this from {quote(data.from)}</>;
        case 'description':
            return 'updated the description';
        case 'subtask_added':
            return <>added the subtask {quote(data.title)}</>;
        case 'subtask_completed':
            return <>completed {quote(data.title)}</>;
        case 'subtask_reopened':
            return <>reopened {quote(data.title)}</>;
        case 'subtask_removed':
            return <>removed the subtask {quote(data.title)}</>;
        case 'attachment_added':
            return <>attached {quote(data.name)}</>;
        case 'attachment_removed':
            return <>removed the attachment {quote(data.name)}</>;
        case 'tagged':
            return (
                <>
                    added the tag{' '}
                    <TagBadge
                        tag={{
                            name: text(data.name),
                            color: text(data.color, '#64748b'),
                        }}
                        className="mx-0.5 align-middle"
                    />
                </>
            );
        case 'untagged':
            return <>removed the tag {quote(data.name)}</>;
        case 'custom_field':
            return describeFieldChange(data);
        case 'github_pr_linked':
            return <>linked pull request {pullRequest(data)}</>;
        case 'github_pr_merged':
            return <>merged pull request {pullRequest(data)}</>;
        case 'github_pr_closed':
            return <>closed pull request {pullRequest(data)} without merging</>;
        case 'github_pr_reopened':
            return <>reopened pull request {pullRequest(data)}</>;
        case 'github_commit':
            return (
                <>
                    mentioned this in commit{' '}
                    <a
                        href={text(data.url)}
                        target="_blank"
                        rel="noreferrer"
                        className="font-mono text-foreground hover:underline"
                    >
                        {text(data.sha)}
                    </a>{' '}
                    in {text(data.repository)}
                </>
            );
        default:
            return 'updated this task';
    }
}

/** A link to the pull request a GitHub history entry is about. */
function pullRequest(data: Activity['data']): ReactNode {
    return (
        <>
            <a
                href={text(data.url)}
                target="_blank"
                rel="noreferrer"
                className="text-foreground hover:underline"
            >
                #{typeof data.number === 'number' ? data.number : '?'}{' '}
                {quote(data.title)}
            </a>{' '}
            in {text(data.repository)}
        </>
    );
}

function describeFieldChange(data: Activity['data']): ReactNode {
    const name = <span className="text-foreground">{text(data.name)}</span>;
    const value = (value: unknown) => {
        if (data.type === 'date') {
            return <q className="text-foreground">{formatDue(text(value))}</q>;
        }

        if (data.type === 'number' && text(value) !== '') {
            return (
                <q className="text-foreground">
                    {Number(text(value)).toLocaleString('en-GB', {
                        maximumFractionDigits: 10,
                    })}
                </q>
            );
        }

        return quote(value);
    };

    if (data.type === 'checkbox') {
        return data.to ? <>checked {name}</> : <>unchecked {name}</>;
    }

    if (!data.to) {
        return <>cleared {name}</>;
    }

    return data.from ? (
        <>
            changed {name} from {value(data.from)} to {value(data.to)}
        </>
    ) : (
        <>
            set {name} to {value(data.to)}
        </>
    );
}

/** Who a comment may mention: internal notes leave clients out, as they can't read them. */
function mentionable(members: Member[], internal: boolean): Member[] {
    return internal ? members.filter((member) => !member.isClient) : members;
}

function CommentItem({ task, comment }: { task: Task; comment: Comment }) {
    const { auth } = usePage().props;
    const { members, canEdit, project } = useProject();
    const [creating, setCreating] = useState(false);
    const row = useRef<HTMLLIElement>(null);
    const target =
        Number(
            new URLSearchParams(usePage().url.split('?')[1]).get('comment'),
        ) === comment.id;
    useEffect(() => {
        if (target) row.current?.scrollIntoView({ block: 'center' });
    }, [target]);
    const [editing, setEditing] = useState(false);
    const author = comment.user?.name ?? 'Deleted user';
    const member = members.find((member) => member.id === comment.user?.id);
    const isClient = member?.isClient ?? false;
    const mine = comment.user?.id === auth.user.id;

    return (
        <li
            ref={row}
            className={cn(
                'group flex gap-3 rounded-md p-2',
                target && 'bg-muted ring-1 ring-border',
                comment.is_internal &&
                    'bg-amber-50 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:ring-amber-500/30',
            )}
        >
            <MemberAvatar
                member={{ name: author, avatar: member?.avatar }}
                className="mt-0.5 size-7"
            />
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 text-xs">
                    <span className="font-medium">{author}</span>
                    {isClient && (
                        <span className="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground uppercase">
                            Client
                        </span>
                    )}
                    {comment.is_internal && (
                        <span className="flex items-center gap-1 font-medium text-amber-700 dark:text-amber-400">
                            <Lock className="size-3" /> Internal note
                        </span>
                    )}
                    <span className="text-muted-foreground">
                        {formatDateTime(comment.created_at)}
                    </span>
                    {comment.edited_at && (
                        <span
                            className="text-muted-foreground"
                            title={`Edited ${formatDateTime(comment.edited_at)}`}
                        >
                            (edited)
                        </span>
                    )}
                    {(canEdit || mine) && !editing && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    className="ml-auto size-7 text-muted-foreground"
                                    aria-label="Comment actions"
                                >
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                {canEdit && (
                                    <DropdownMenuItem
                                        onSelect={() => setCreating(true)}
                                    >
                                        <ListPlus /> Create task from comment
                                    </DropdownMenuItem>
                                )}
                                {mine && (
                                    <>
                                        <DropdownMenuItem
                                            onSelect={() => setEditing(true)}
                                        >
                                            <Pencil /> Edit comment
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            variant="destructive"
                                            onSelect={() =>
                                                confirm(
                                                    'Delete this comment?',
                                                ) &&
                                                deleteComment(task, comment)
                                            }
                                        >
                                            <Trash2 /> Delete comment
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                    {creating && (
                        <CommentTaskDialog
                            task={task}
                            comment={comment}
                            onClose={() => setCreating(false)}
                        />
                    )}
                </div>
                {editing ? (
                    <CommentEditor
                        task={task}
                        comment={comment}
                        onClose={() => setEditing(false)}
                    />
                ) : (
                    <p className="mt-1 text-sm whitespace-pre-wrap">
                        <CommentBody body={comment.body} />
                    </p>
                )}
                {comment.screenshot_count > 0 && (
                    <div className="mt-2 flex flex-wrap gap-2">
                        {Array.from(
                            { length: comment.screenshot_count },
                            (_, index) => {
                                const url = screenshot.url({
                                    project: task.project_id,
                                    task: task.id,
                                    comment: comment.id,
                                    index,
                                });
                                return (
                                    <a
                                        key={index}
                                        href={url}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <img
                                            loading="lazy"
                                            className="max-h-32 max-w-full rounded-md border"
                                            src={url}
                                            alt={'Screenshot ' + (index + 1)}
                                        />
                                    </a>
                                );
                            },
                        )}
                    </div>
                )}
                {comment.linked_tasks.map((link) => (
                    <Link
                        key={link.id}
                        className="mt-2 block truncate text-xs font-medium hover:underline"
                        href={showProject.url(
                            { project: project.id },
                            { query: { task: link.id } },
                        )}
                    >
                        ↳ {taskKey(project.key, link)} · {link.title}
                    </Link>
                ))}
            </div>
        </li>
    );
}

/** The comment's text, with each @-mention picked out. */
function CommentBody({ body }: { body: string }) {
    const { auth } = usePage().props;

    return splitMentions(body).map((segment, index) =>
        segment.kind === 'text' ? (
            <span key={index}>{segment.text}</span>
        ) : (
            <span
                key={index}
                className={cn(
                    'rounded px-1 font-medium',
                    segment.mention.id === auth.user.id
                        ? 'bg-primary/20 text-primary'
                        : 'bg-primary/10 text-primary',
                )}
            >
                @{segment.mention.name}
            </span>
        ),
    );
}

/** Rewording one of your own comments, in place. */
function CommentEditor({
    task,
    comment,
    onClose,
}: {
    task: Task;
    comment: Comment;
    onClose: () => void;
}) {
    const { members } = useProject();
    const [draft, setDraft] = useState(() => toDraft(comment.body));
    const [saving, setSaving] = useState(false);

    const body = toBody(draft.text.trim(), draft.mentions);
    const unchanged = body === comment.body;

    const save = () => {
        if (draft.text.trim() === '' || saving) {
            return;
        }

        if (unchanged) {
            onClose();

            return;
        }

        setSaving(true);
        updateComment(task, comment, body, {
            onSuccess: onClose,
            onFinish: () => setSaving(false),
        });
    };

    return (
        <form
            className="mt-1 flex flex-col gap-2 rounded-md border bg-background p-2 focus-within:ring-2 focus-within:ring-ring"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <MentionTextarea
                value={draft.text}
                mentions={draft.mentions}
                onChange={(text, mentions) => setDraft({ text, mentions })}
                members={mentionable(members, comment.is_internal)}
                onSubmit={save}
                onCancel={onClose}
                placement="below"
                rows={3}
                autoFocus
                aria-label="Edit comment"
            />
            <div className="flex items-center justify-end gap-2">
                <span className="mr-auto text-xs text-muted-foreground">
                    Esc to cancel
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={onClose}
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    size="sm"
                    disabled={draft.text.trim() === '' || saving}
                >
                    Save
                </Button>
            </div>
        </form>
    );
}

type CommentDraft = { body: string; mentions: Mention[]; internal: boolean };
const emptyDraft: CommentDraft = { body: '', mentions: [], internal: false };

function readDraft(key: string): CommentDraft {
    try {
        const draft = JSON.parse(sessionStorage.getItem(key) ?? 'null');
        if (
            typeof draft?.body === 'string' &&
            typeof draft.internal === 'boolean' &&
            Array.isArray(draft.mentions) &&
            draft.mentions.every(
                (item: Mention) =>
                    typeof item?.id === 'number' &&
                    typeof item.name === 'string',
            )
        ) {
            return draft;
        }
    } catch {
        // Storage may be unavailable or contain an older draft format.
    }
    return emptyDraft;
}

function writeDraft(key: string, draft: CommentDraft) {
    try {
        if (draft.body) {
            sessionStorage.setItem(key, JSON.stringify(draft));
        } else {
            sessionStorage.removeItem(key);
        }
    } catch {
        // Keep the form usable if browser storage is disabled or full.
    }
}

function PastedImage({
    file,
    remove,
    disabled,
}: {
    file: File;
    remove: () => void;
    disabled: boolean;
}) {
    const [url, setUrl] = useState('');
    useEffect(() => {
        const preview = URL.createObjectURL(file);
        setUrl(preview);
        return () => URL.revokeObjectURL(preview);
    }, [file]);

    return (
        <div className="relative">
            {url && (
                <img
                    src={url}
                    alt={file.name}
                    className="size-14 rounded border object-cover"
                />
            )}
            <Button
                type="button"
                variant="outline"
                size="icon"
                className="absolute -top-1 -right-1 size-5 rounded-full"
                disabled={disabled}
                onClick={remove}
                aria-label="Remove screenshot"
            >
                <X className="size-3" />
            </Button>
        </div>
    );
}

/** The comment box. Pinned to the bottom of the task panel. */
export function CommentForm({
    task,
    imageDrafts,
}: {
    task: Task;
    imageDrafts: React.RefObject<
        Map<string, { files: File[]; internal: boolean }>
    >;
}) {
    const { canEdit, members } = useProject();
    const { auth } = usePage().props;
    // Never reopen a team member's internal draft in a client form.
    const key = 'comment-draft:' + [auth.user.id, task.id, canEdit].join(':');
    const [draft, setDraft] = useState(emptyDraft);
    const [images, setImages] = useState<File[]>([]);
    const [error, setError] = useState('');
    const empty = !draft.body.trim() && !images.length;
    const { body, mentions, internal } = draft;
    const [sending, setSending] = useState(false);

    useEffect(() => {
        const saved = readDraft(key);
        const pasted = imageDrafts.current.get(key);
        setDraft(pasted ? { ...saved, internal: pasted.internal } : saved);
        setImages(pasted?.files ?? []);
    }, [key, imageDrafts]);

    const updateDraft = (next: CommentDraft, files = images) => {
        setDraft(next);
        writeDraft(key, next);
        setImages(files);
        if (files.length) {
            imageDrafts.current.set(key, { files, internal: next.internal });
        } else {
            imageDrafts.current.delete(key);
        }
    };

    const submit = () => {
        if (empty || sending) {
            return;
        }

        setError('');
        setSending(true);
        addComment(
            task,
            {
                body: toBody(body.trim(), mentions),
                is_internal: internal,
                ...(images.length ? { screenshots: images } : {}),
            },
            {
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ?? 'Could not send comment.',
                    ),
                onSuccess: () => {
                    updateDraft(emptyDraft, []);
                },
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <form
            onPaste={(event) => {
                const pasted = Array.from(event.clipboardData.files).filter(
                    (file) => file.type.startsWith('image/'),
                );
                if (!pasted.length || sending) return;
                event.preventDefault();
                if (
                    pasted.some(
                        (file) =>
                            ![
                                'image/png',
                                'image/jpeg',
                                'image/webp',
                                'image/gif',
                            ].includes(file.type),
                    )
                ) {
                    toast.error('Paste a PNG, JPEG, WebP or GIF image.');
                    return;
                }
                const next = [...images, ...pasted];
                if (
                    next.length > 5 ||
                    next.reduce((bytes, file) => bytes + file.size, 0) >
                        10 * 1024 * 1024
                ) {
                    toast.error('Add up to 5 screenshots totalling 10 MB.');
                    return;
                }
                setError('');
                updateDraft(draft, next);
            }}
            className={cn(
                'flex flex-col gap-2 rounded-md border p-2 focus-within:ring-2 focus-within:ring-ring',
                internal &&
                    'border-amber-300 bg-amber-50 dark:border-amber-500/40 dark:bg-amber-500/10',
            )}
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <MentionTextarea
                value={body}
                mentions={mentions}
                disabled={sending}
                onChange={(body, mentions) =>
                    updateDraft({ body, mentions, internal })
                }
                members={mentionable(members, internal)}
                onSubmit={submit}
                rows={2}
                aria-label="Comment"
                placeholder={
                    internal
                        ? 'Internal note — only your team can see this. Type @ to mention someone.'
                        : 'Write a comment, paste a screenshot or type @ to mention someone…'
                }
            />
            {images.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {images.map((image, index) => (
                        <PastedImage
                            key={index}
                            file={image}
                            disabled={sending}
                            remove={() =>
                                updateDraft(
                                    draft,
                                    images.filter((_, i) => i !== index),
                                )
                            }
                        />
                    ))}
                </div>
            )}
            {error && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
            <div className="flex items-center gap-3">
                {canEdit && (
                    <label className="flex items-center gap-1.5 text-xs text-muted-foreground">
                        <Checkbox
                            checked={internal}
                            disabled={sending}
                            onCheckedChange={(checked) =>
                                updateDraft({
                                    ...draft,
                                    internal: checked === true,
                                })
                            }
                        />
                        <Lock className="size-3" /> Internal note
                    </label>
                )}
                <Button
                    type="submit"
                    size="sm"
                    className="ml-auto"
                    disabled={empty || sending}
                >
                    {internal ? 'Add note' : 'Comment'}
                </Button>
            </div>
        </form>
    );
}
