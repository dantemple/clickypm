import { toast } from 'sonner';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { createTask, formatFileSize } from '@/lib/tasks';
import { cn } from '@/lib/utils';
import type { ProjectStats } from '@/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

export function NewTaskDialog({
    projectId,
    projects,
    personalId,
    isRequest,
    maxUploadMegabytes,
    open,
    onOpenChange,
}: {
    projectId: number;
    projects?: Pick<ProjectStats, 'id' | 'name'>[];
    personalId?: number;
    isRequest: boolean;
    maxUploadMegabytes: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [selected, setSelected] = useState(projectId);
    const [mine, setMine] = useState(true);
    const [due, setDue] = useState('');
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [files, setFiles] = useState<File[]>([]);
    const [processing, setProcessing] = useState(false);

    // Everything goes up in one request here, so cap the combined size.
    const totalBytes = files.reduce((sum, file) => sum + file.size, 0);
    const tooBig = totalBytes > maxUploadMegabytes * 1024 * 1024;

    const submit = () => {
        if (title.trim() === '' || tooBig) {
            return;
        }

        setProcessing(true);
        createTask(
            projects ? selected : projectId,
            {
                title: title.trim(),
                ...(personalId
                    ? {
                          assignee_id: mine ? personalId : null,
                          due_date: due || null,
                      }
                    : {}),
                description: description.trim() || null,
                ...(files.length > 0 ? { attachments: files } : {}),
            },
            {
                onSuccess: () => {
                    setTitle('');
                    setDescription('');
                    setFiles([]);
                    if (personalId) toast.success('Task created');
                    setMine(true);
                    setDue('');
                    onOpenChange(false);
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <form
                    className="space-y-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {isRequest ? 'Request a task' : 'New task'}
                        </DialogTitle>
                        <DialogDescription>
                            {isRequest
                                ? 'The team will review your request before it’s added to the project. You can follow up in the comments.'
                                : 'Added to the first open status. You can set the rest afterwards.'}
                        </DialogDescription>
                    </DialogHeader>

                    {projects && (
                        <label className="grid gap-2 text-sm font-medium">
                            Project
                            <select
                                required
                                className="rounded-md border bg-background p-2"
                                value={selected}
                                onChange={(event) =>
                                    setSelected(Number(event.target.value))
                                }
                            >
                                {projects.map((project) => (
                                    <option key={project.id} value={project.id}>
                                        {project.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="new-task-title">Title</Label>
                        <Input
                            id="new-task-title"
                            autoFocus
                            value={title}
                            placeholder={
                                isRequest ? 'What do you need?' : 'Task name'
                            }
                            onChange={(event) => setTitle(event.target.value)}
                        />
                    </div>

                    {personalId && (
                        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={mine}
                                    onChange={(e) => setMine(e.target.checked)}
                                />
                                Assign to me
                            </label>
                            <label className="flex items-center gap-2">
                                Due date
                                <Input
                                    type="date"
                                    value={due}
                                    onChange={(e) => setDue(e.target.value)}
                                />
                            </label>
                        </div>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="new-task-description">
                            Details{' '}
                            <span className="font-normal text-muted-foreground">
                                (optional)
                            </span>
                        </Label>
                        <textarea
                            id="new-task-description"
                            rows={4}
                            value={description}
                            className="rounded-md border bg-transparent px-3 py-2 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            onChange={(event) =>
                                setDescription(event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="new-task-files">
                            Attachments{' '}
                            <span className="font-normal text-muted-foreground">
                                (optional, up to {maxUploadMegabytes} MB in
                                total)
                            </span>
                        </Label>
                        <Input
                            id="new-task-files"
                            type="file"
                            multiple
                            onChange={(event) =>
                                setFiles(Array.from(event.target.files ?? []))
                            }
                        />
                        {files.length > 0 && (
                            <p
                                className={cn(
                                    'text-xs text-muted-foreground',
                                    tooBig && 'text-destructive',
                                )}
                            >
                                {files.length}{' '}
                                {files.length === 1 ? 'file' : 'files'},{' '}
                                {formatFileSize(totalBytes)}
                                {tooBig &&
                                    ' — too large; attach the rest from the task once it’s created.'}
                            </p>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={
                                title.trim() === '' || tooBig || processing
                            }
                        >
                            {isRequest ? 'Send request' : 'Create task'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
