import { useForm } from '@inertiajs/react';
import { Check, ChevronRight, Inbox, MessageSquare, X } from 'lucide-react';
import { useState } from 'react';
import { useProject } from '@/components/projects/project-context';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { acceptTask, formatDateTime } from '@/lib/tasks';
import { decline } from '@/routes/projects/tasks';
import { cn } from '@/lib/utils';
import type { Task } from '@/types';

export function DeclineRequest({ task }: { task: Task }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    size="sm"
                    variant="ghost"
                    className="h-7 text-muted-foreground"
                >
                    <X /> Decline
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(
                            decline.url({
                                project: task.project_id,
                                task: task.id,
                            }),
                            {
                                preserveScroll: true,
                                onSuccess: () => setOpen(false),
                            },
                        );
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Decline request?</DialogTitle>
                        <DialogDescription className="wrap-anywhere">
                            {task.created_by?.name ?? 'The requester'} will be
                            notified and can still read “{task.title}” and its
                            discussion.
                        </DialogDescription>
                    </DialogHeader>
                    <label className="block text-sm font-medium">
                        Reason visible to the client (optional)
                        <textarea
                            className="mt-2 block w-full rounded-md border bg-transparent p-2 font-normal"
                            rows={3}
                            maxLength={2000}
                            value={form.data.reason}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    {form.errors.reason && (
                        <p role="alert" className="text-sm text-destructive">
                            {form.errors.reason}
                        </p>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Decline request
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function RequestsInbox({
    requests,
    searching,
}: {
    requests: Task[];
    searching: boolean;
}) {
    return (
        <>
            <RequestGroup
                key={searching ? 'matches' : 'pending'}
                requests={requests.filter((task) => !task.declined_at)}
            />
            <RequestGroup
                key={searching ? 'history-matches' : 'history'}
                requests={requests
                    .filter((task) => task.declined_at)
                    .sort((a, b) =>
                        (b.declined_at ?? '').localeCompare(
                            a.declined_at ?? '',
                        ),
                    )}
                declined
                initiallyOpen={searching}
            />
        </>
    );
}

function RequestGroup({
    requests,
    declined = false,
    initiallyOpen = true,
}: {
    requests: Task[];
    declined?: boolean;
    initiallyOpen?: boolean;
}) {
    const { canEdit, openTask } = useProject();
    const [open, setOpen] = useState(initiallyOpen);

    if (requests.length === 0) {
        return null;
    }

    return (
        <section
            className={cn(
                'mx-4 mt-4 overflow-hidden rounded-lg border',
                !declined &&
                    'border-amber-300/70 bg-amber-50/60 dark:border-amber-500/30 dark:bg-amber-500/5',
            )}
        >
            <button
                type="button"
                className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm font-medium"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
            >
                <ChevronRight
                    className={cn(
                        'size-4 text-muted-foreground transition-transform',
                        open && 'rotate-90',
                    )}
                />
                <Inbox
                    className={cn('size-4', !declined && 'text-amber-600')}
                />
                {declined
                    ? 'Declined requests'
                    : canEdit
                      ? 'Client requests to triage'
                      : 'Requests awaiting review'}
                <span className="text-muted-foreground">{requests.length}</span>
            </button>

            {open && (
                <ul className="divide-y border-t">
                    {requests.map((task) => (
                        <li
                            key={task.id}
                            className="flex items-center gap-3 px-3 py-2 text-sm"
                        >
                            <button
                                type="button"
                                className="min-w-0 flex-1 text-left"
                                onClick={() => openTask(task)}
                            >
                                <span className="block truncate font-medium hover:underline">
                                    {task.title}
                                </span>
                                <span className="block truncate text-xs text-muted-foreground">
                                    {task.created_by?.name ?? 'Someone'} ·{' '}
                                    {formatDateTime(
                                        task.declined_at ?? task.created_at,
                                    )}
                                </span>
                            </button>
                            {task.comments_count > 0 && (
                                <span className="flex items-center gap-1 text-xs text-muted-foreground">
                                    <MessageSquare className="size-3.5" />
                                    {task.comments_count}
                                </span>
                            )}
                            {canEdit && !declined && (
                                <div className="flex shrink-0 gap-1">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="h-7"
                                        onClick={() => acceptTask(task)}
                                    >
                                        <Check /> Accept
                                    </Button>
                                    <DeclineRequest task={task} />
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
