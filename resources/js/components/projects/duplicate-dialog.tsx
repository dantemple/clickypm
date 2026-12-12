import { useForm } from '@inertiajs/react';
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
import { duplicate as duplicateProject } from '@/routes/projects';
import { duplicate as duplicateTask } from '@/routes/projects/tasks';
import type { Project, Task } from '@/types';

export function DuplicateDialog({
    project,
    task,
    onClose,
}: {
    project: Project;
    task?: Task;
    onClose: () => void;
}) {
    const form = useForm({
        name: ('Copy of ' + (task?.title ?? project.name)).slice(0, 255),
    });
    const kind = task ? 'task' : 'project';
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const url = task
                            ? duplicateTask.url({
                                  project: project.id,
                                  task: task.id,
                              })
                            : duplicateProject.url({ project: project.id });
                        form.transform(({ name }) =>
                            task ? { title: name } : { name },
                        );
                        form.post(url, {
                            preserveState: 'errors',
                            onSuccess: onClose,
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Duplicate {kind}</DialogTitle>
                        <DialogDescription>
                            {task
                                ? 'Copies details, tags, custom fields and subtasks.'
                                : 'Creates an internal project with the same views, statuses, tasks and dependencies. Client requests awaiting review and declined requests stay here.'}{' '}
                            Work starts open, without assignees, dates, files or
                            history.
                        </DialogDescription>
                    </DialogHeader>
                    <Input
                        aria-label={task ? 'Task title' : 'Project name'}
                        maxLength={255}
                        required
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                    />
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
                            disabled={form.processing || !form.data.name.trim()}
                        >
                            Duplicate {kind}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
