import { useForm, usePage } from '@inertiajs/react';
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
} from '@/components/ui/dialog';
import { formatDateTime } from '@/lib/tasks';
import { store, update } from '@/routes/projects/tasks/approval';
import type { Task, TaskApproval } from '@/types';

export default function ApprovalPanel({
    task,
    approval,
    requesting,
    onClose,
}: {
    task: Task;
    approval?: TaskApproval | null;
    requesting: boolean;
    onClose: () => void;
}) {
    const { members, canEdit } = useProject();
    const { auth } = usePage().props;
    const clients = members.filter((member) => member.isClient);
    const [changing, setChanging] = useState(false);
    const request = useForm({
        reviewer_id: clients.length === 1 ? String(clients[0].id) : '',
    });
    const decision = useForm({ reason: '' });
    const route = { project: task.project_id, task: task.id };
    const decide = (state: 'approved' | 'changes' | 'cancelled') => {
        if (!approval) return;
        decision.transform(({ reason }) => ({
            id: approval.id,
            state,
            reason: state === 'changes' ? reason : null,
        }));
        decision.patch(update.url(route), {
            preserveScroll: true,
            onSuccess: () => setChanging(false),
        });
    };
    const pending = approval?.state === 'pending';
    const reviewer = members.find(
        (member) => member.id === approval?.reviewer_id,
    );
    const mine = approval?.reviewer_id === auth.user.id;
    return (
        <>
            {requesting && canEdit && (
                <Dialog open onOpenChange={(open) => !open && onClose()}>
                    <DialogContent>
                        <form
                            className="space-y-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                request.post(store.url(route), {
                                    preserveScroll: true,
                                    onSuccess: onClose,
                                });
                            }}
                        >
                            <DialogHeader>
                                <DialogTitle>Request approval</DialogTitle>
                                <DialogDescription>
                                    The client will be notified. Changing the
                                    title, description or attached files will
                                    reset the approval.
                                </DialogDescription>
                            </DialogHeader>
                            {clients.length ? (
                                <select
                                    aria-label="Reviewer"
                                    className="w-full rounded-md border bg-background p-2 text-sm"
                                    required
                                    value={request.data.reviewer_id}
                                    onChange={(event) =>
                                        request.setData(
                                            'reviewer_id',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="" disabled>
                                        Choose a client
                                    </option>
                                    {clients.map((client) => (
                                        <option
                                            key={client.id}
                                            value={client.id}
                                        >
                                            {client.name}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <p className="text-sm">
                                    Invite a client to this workspace first.
                                </p>
                            )}
                            {request.errors.reviewer_id && (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {request.errors.reviewer_id}
                                </p>
                            )}
                            <DialogFooter>
                                <Button
                                    disabled={
                                        request.processing ||
                                        !request.data.reviewer_id
                                    }
                                >
                                    Send request
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            )}
            {approval && (
                <section className="space-y-2 border-b bg-muted/40 px-4 py-3 text-sm">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <p className="font-medium">
                                {pending
                                    ? mine
                                        ? 'Your approval is requested'
                                        : 'Awaiting approval from ' +
                                          (reviewer?.name ?? 'client')
                                    : approval.state === 'approved'
                                      ? 'Approved by ' +
                                        (reviewer?.name ?? 'client')
                                      : 'Changes requested by ' +
                                        (reviewer?.name ?? 'client')}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {formatDateTime(
                                    approval.decided_at ??
                                        approval.requested_at,
                                )}
                            </p>
                        </div>
                        {pending && canEdit && (
                            <Button
                                size="sm"
                                variant="ghost"
                                disabled={decision.processing}
                                onClick={() => decide('cancelled')}
                            >
                                Cancel request
                            </Button>
                        )}
                        {pending && mine && !canEdit && !changing && (
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    disabled={decision.processing}
                                    onClick={() => decide('approved')}
                                >
                                    Approve
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={decision.processing}
                                    onClick={() => setChanging(true)}
                                >
                                    Request changes
                                </Button>
                            </div>
                        )}
                    </div>
                    {approval.reason && (
                        <p className="wrap-anywhere whitespace-pre-wrap">
                            {approval.reason}
                        </p>
                    )}
                    {pending && mine && changing && (
                        <form
                            className="space-y-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                decide('changes');
                            }}
                        >
                            <textarea
                                autoFocus
                                required
                                maxLength={2000}
                                placeholder="What needs to change?"
                                aria-label="Requested changes"
                                className="block w-full rounded-md border bg-background p-2"
                                value={decision.data.reason}
                                onChange={(event) =>
                                    decision.setData(
                                        'reason',
                                        event.target.value,
                                    )
                                }
                            />
                            <Button
                                size="sm"
                                disabled={
                                    decision.processing ||
                                    !decision.data.reason.trim()
                                }
                            >
                                Send changes
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setChanging(false)}
                            >
                                Cancel
                            </Button>
                        </form>
                    )}
                    {Object.values(decision.errors).map((error) => (
                        <p
                            key={error}
                            role="alert"
                            className="text-destructive"
                        >
                            {error}
                        </p>
                    ))}
                </section>
            )}
        </>
    );
}
