import { useForm } from '@inertiajs/react';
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
import { Input } from '@/components/ui/input';
import { toDraft } from '@/lib/mentions';
import { createTask } from '@/routes/projects/tasks/comments';
import type { Comment, Task } from '@/types';

export function CommentTaskDialog({
    task,
    comment,
    onClose,
}: {
    task: Task;
    comment: Comment;
    onClose: () => void;
}) {
    const { members, project } = useProject();
    const privateSource =
        (comment.is_internal || task.needs_triage) &&
        !project.hidden_from_clients;
    const body = privateSource ? '' : toDraft(comment.body).text;
    const form = useForm({
        title: body.trim().split('\n')[0].slice(0, 120),
        description: body,
        assignee_id: '',
        due_date: '',
    });
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(
                            createTask.url({
                                project: project.id,
                                task: task.id,
                                comment: comment.id,
                            }),
                            { preserveScroll: true, onSuccess: onClose },
                        );
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Create task from comment</DialogTitle>
                        <DialogDescription>
                            {privateSource
                                ? 'This task will be visible to clients. Write a public summary of the private discussion.'
                                : 'The new task will link back to this comment and its screenshots.'}
                        </DialogDescription>
                    </DialogHeader>
                    <label className="grid gap-2 text-sm font-medium">
                        Title
                        <Input
                            required
                            maxLength={255}
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData('title', e.target.value)
                            }
                        />
                    </label>
                    <label className="grid gap-2 text-sm font-medium">
                        Details
                        <textarea
                            className="rounded-md border bg-background p-2 font-normal"
                            rows={4}
                            maxLength={20000}
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                        />
                    </label>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="grid min-w-0 gap-2 text-sm font-medium">
                            Assignee
                            <select
                                className="h-9 w-full rounded-md border bg-background px-2 font-normal"
                                value={form.data.assignee_id}
                                onChange={(e) =>
                                    form.setData('assignee_id', e.target.value)
                                }
                            >
                                <option value="">Unassigned</option>
                                {members.map((member) => (
                                    <option key={member.id} value={member.id}>
                                        {member.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-2 text-sm font-medium">
                            Due date
                            <Input
                                type="date"
                                value={form.data.due_date}
                                onChange={(e) =>
                                    form.setData('due_date', e.target.value)
                                }
                            />
                        </label>
                    </div>
                    {Object.values(form.errors).map((error) => (
                        <p
                            key={error}
                            role="alert"
                            className="text-sm text-destructive"
                        >
                            {error}
                        </p>
                    ))}
                    <DialogFooter>
                        <Button
                            disabled={
                                form.processing || !form.data.title.trim()
                            }
                        >
                            Create task
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
