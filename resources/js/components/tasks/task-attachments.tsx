import { usePage } from '@inertiajs/react';
import { Download, Trash2 } from 'lucide-react';
import {
    FileThumbnail,
    UploadProgressBar,
    useFileUpload,
} from '@/components/file-upload';
import type { FileUpload, UploadProgress } from '@/components/file-upload';
import { useProject } from '@/components/projects/project-context';
import {
    deleteAttachment,
    formatDateTime,
    formatFileSize,
    uploadAttachment,
} from '@/lib/tasks';
import type { Attachment, Task } from '@/types';

/** Everything needed to add files to a task. */
export function useAttachmentUpload(task: Task): FileUpload {
    return useFileUpload((file, callbacks) =>
        uploadAttachment(task, file, callbacks),
    );
}

/** The files on a task, one row each. */
export function TaskAttachments({
    task,
    attachments,
    progress,
}: {
    task: Task;
    attachments: Attachment[];
    progress: UploadProgress | null;
}) {
    return (
        <section className="flex flex-col gap-2 border-t px-4 py-3">
            <h3 className="text-sm font-medium">
                Attachments{' '}
                {attachments.length > 0 && (
                    <span className="font-normal text-muted-foreground">
                        {attachments.length}
                    </span>
                )}
            </h3>

            <ul className="flex flex-col">
                {attachments.map((attachment) => (
                    <AttachmentRow
                        key={attachment.id}
                        task={task}
                        attachment={attachment}
                    />
                ))}
            </ul>

            <UploadProgressBar progress={progress} />
        </section>
    );
}

function AttachmentRow({
    task,
    attachment,
}: {
    task: Task;
    attachment: Attachment;
}) {
    const { auth } = usePage().props;
    const { canEdit } = useProject();
    const canDelete = canEdit || attachment.user?.id === auth.user.id;

    return (
        <li className="group -mx-1 flex items-center gap-3 rounded-md px-1 py-1.5 hover:bg-muted/50">
            <FileThumbnail
                name={attachment.name}
                previewUrl={attachment.preview_url}
            />
            <div className="min-w-0 flex-1">
                <a
                    href={attachment.download_url}
                    className="block truncate text-sm font-medium hover:underline"
                >
                    {attachment.name}
                </a>
                <p className="truncate text-xs text-muted-foreground">
                    {formatFileSize(attachment.size)} ·{' '}
                    {attachment.user?.name ?? 'Someone'} ·{' '}
                    {formatDateTime(attachment.created_at)}
                </p>
            </div>
            <a
                href={attachment.download_url}
                title="Download"
                className="rounded p-1 text-muted-foreground opacity-0 group-hover:opacity-100 hover:bg-muted hover:text-foreground focus-visible:opacity-100"
            >
                <Download className="size-3.5" />
            </a>
            {canDelete && (
                <button
                    type="button"
                    title="Delete"
                    className="rounded p-1 text-muted-foreground opacity-0 group-hover:opacity-100 hover:bg-muted hover:text-destructive focus-visible:opacity-100"
                    onClick={() =>
                        confirm(`Delete ${attachment.name}?`) &&
                        deleteAttachment(task, attachment)
                    }
                >
                    <Trash2 className="size-3.5" />
                </button>
            )}
        </li>
    );
}
