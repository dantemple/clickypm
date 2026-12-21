import {
    Download,
    FolderOpen,
    Lock,
    LockOpen,
    MoreHorizontal,
    Search,
    SearchX,
    Trash2,
    Upload,
} from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import {
    FileThumbnail,
    UploadProgressBar,
    useFileUpload,
} from '@/components/file-upload';
import { useProject } from '@/components/projects/project-context';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { deleteDocument, shareDocument, uploadDocument } from '@/lib/documents';
import { formatDateTime, formatFileSize, taskKey } from '@/lib/tasks';
import type { ProjectFile } from '@/types';

const SOURCES = {
    any: 'All sources',
    document: 'Project documents',
    attachment: 'Task attachments',
    screenshot: 'Comment screenshots',
};

const KINDS = {
    any: 'All files',
    image: 'Images',
    other: 'Other files',
};

/** The project's own documents, together with every file on its tasks. */
export function DocumentsView({
    files,
    maxUploadMegabytes,
    onOpenTask,
}: {
    files: ProjectFile[];
    maxUploadMegabytes: number;
    onOpenTask: (taskId: number, commentId?: number) => void;
}) {
    const { project, canEdit } = useProject();
    const [search, setSearch] = useState('');
    const [source, setSource] = useState<keyof typeof SOURCES>('any');
    const [kind, setKind] = useState<keyof typeof KINDS>('any');
    const upload = useFileUpload((file, callbacks) =>
        uploadDocument(project.id, file, callbacks),
    );
    const dragging = usePageDrop(upload.uploadAll, canEdit);

    const term = search.trim().toLowerCase();
    const visible = files.filter(
        (file) =>
            (source === 'any' || file.source === source) &&
            (kind === 'any' || file.is_image === (kind === 'image')) &&
            (file.name.toLowerCase().includes(term) ||
                !!file.task?.title.toLowerCase().includes(term)),
    );

    return (
        <>
            <div className="flex flex-wrap items-center gap-2 border-b px-4 py-2">
                <div className="relative">
                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        type="search"
                        value={search}
                        placeholder="Search files"
                        className="h-8 w-48 pl-8 sm:w-60"
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </div>
                <Choice
                    label="Source"
                    options={SOURCES}
                    value={source}
                    onChange={setSource}
                />
                <Choice
                    label="Kind of file"
                    options={KINDS}
                    value={kind}
                    onChange={setKind}
                />
                {canEdit && (
                    <Button
                        size="sm"
                        className="ml-auto"
                        onClick={upload.openPicker}
                    >
                        <Upload /> Upload
                    </Button>
                )}
                {upload.input}
            </div>

            <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <UploadProgressBar progress={upload.progress} />

                {files.length === 0 ? (
                    <EmptyState
                        icon={FolderOpen}
                        title="No documents yet"
                        description={
                            canEdit
                                ? `Drop files here or upload them, up to ${maxUploadMegabytes} MB each. Files added to tasks and comments show up here too.`
                                : 'Files the team shares, and any added to tasks and comments, will show up here.'
                        }
                    >
                        {canEdit && (
                            <Button onClick={upload.openPicker}>
                                <Upload /> Upload files
                            </Button>
                        )}
                    </EmptyState>
                ) : visible.length === 0 ? (
                    <EmptyState
                        icon={SearchX}
                        title="No files match"
                        description="Try a different word, or loosen the filters."
                    >
                        <Button
                            variant="outline"
                            onClick={() => {
                                setSearch('');
                                setSource('any');
                                setKind('any');
                            }}
                        >
                            Clear search and filters
                        </Button>
                    </EmptyState>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {visible.map((file) => (
                            <FileRow
                                key={file.id}
                                file={file}
                                onOpenTask={onOpenTask}
                            />
                        ))}
                    </ul>
                )}
            </div>

            {dragging && (
                <div className="pointer-events-none fixed inset-0 z-50 flex items-center justify-center bg-background/80 p-6">
                    <div className="flex flex-col items-center gap-2 rounded-xl border-2 border-dashed border-primary bg-background px-10 py-8 text-center">
                        <Upload className="size-6 text-primary" />
                        <p className="font-medium">
                            Drop to add to {project.name}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            Only the team will see it until you share it.
                        </p>
                    </div>
                </div>
            )}
        </>
    );
}

function Choice<T extends string>({
    label,
    options,
    value,
    onChange,
}: {
    label: string;
    options: Record<T, string>;
    value: T;
    onChange: (value: T) => void;
}) {
    return (
        <Select value={value} onValueChange={(next) => onChange(next as T)}>
            <SelectTrigger size="sm" aria-label={label} className="w-auto">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {(Object.keys(options) as T[]).map((key) => (
                    <SelectItem key={key} value={key}>
                        {options[key]}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function FileRow({
    file,
    onOpenTask,
}: {
    file: ProjectFile;
    onOpenTask: (taskId: number, commentId?: number) => void;
}) {
    const { project, canEdit } = useProject();
    const { task, document_id: documentId } = file;
    // Screenshots have no filename of their own to download as.
    const download = file.source === 'screenshot' ? file.name : undefined;

    return (
        <li className="flex items-center gap-3 px-3 py-2 hover:bg-muted/40">
            <FileThumbnail name={file.name} previewUrl={file.preview_url} />
            <div className="min-w-0 flex-1">
                <div className="flex items-center gap-2">
                    {file.preview_url ? (
                        <a
                            href={file.preview_url}
                            target="_blank"
                            rel="noreferrer"
                            className="truncate text-sm font-medium hover:underline"
                        >
                            {file.name}
                        </a>
                    ) : (
                        <a
                            href={file.download_url}
                            className="truncate text-sm font-medium hover:underline"
                        >
                            {file.name}
                        </a>
                    )}
                    {canEdit && file.team_only && (
                        <span className="flex shrink-0 items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-xs text-muted-foreground">
                            <Lock className="size-3" /> Team only
                        </span>
                    )}
                </div>
                <p className="flex flex-wrap gap-x-1.5 text-xs text-muted-foreground">
                    <span>{file.user?.name ?? 'Someone'}</span>
                    <span>· {formatDateTime(file.created_at)}</span>
                    {file.size !== null && (
                        <span>· {formatFileSize(file.size)}</span>
                    )}
                    {task && (
                        <button
                            type="button"
                            className="max-w-full truncate text-left hover:text-foreground hover:underline"
                            onClick={() =>
                                onOpenTask(
                                    task.id,
                                    file.comment_id ?? undefined,
                                )
                            }
                        >
                            · {taskKey(project.key, task)} {task.title}
                        </button>
                    )}
                </p>
            </div>
            <Button asChild variant="ghost" size="icon" className="size-8">
                <a
                    href={file.download_url}
                    download={download}
                    aria-label={`Download ${file.name}`}
                    title="Download"
                >
                    <Download />
                </a>
            </Button>
            {canEdit && documentId !== null && (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            aria-label={`Options for ${file.name}`}
                        >
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem
                            onSelect={() =>
                                shareDocument(
                                    project.id,
                                    documentId,
                                    file.team_only,
                                )
                            }
                        >
                            {file.team_only ? <LockOpen /> : <Lock />}
                            {file.team_only
                                ? 'Share with clients'
                                : 'Make team only'}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() =>
                                confirm(
                                    `Delete ${file.name}? This can't be undone.`,
                                ) && deleteDocument(project.id, documentId)
                            }
                        >
                            <Trash2 /> Delete
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </li>
    );
}

/**
 * Takes files dropped anywhere on the page. Leaves them alone while a dialog
 * or a task is open, as a task takes drops of its own.
 */
function usePageDrop(
    onFiles: (files: File[]) => void,
    enabled: boolean,
): boolean {
    const [dragging, setDragging] = useState(false);

    const accepts = (event: globalThis.DragEvent) =>
        !event.defaultPrevented &&
        !!event.dataTransfer?.types.includes('Files') &&
        !document.querySelector('[role=dialog]');

    const onDragOver = useEffectEvent((event: globalThis.DragEvent) => {
        if (accepts(event)) {
            event.preventDefault();
            setDragging(true);
        }
    });
    const onDragLeave = useEffectEvent((event: globalThis.DragEvent) => {
        // Null once the pointer has left the window altogether.
        if (event.relatedTarget === null) {
            setDragging(false);
        }
    });
    const onDrop = useEffectEvent((event: globalThis.DragEvent) => {
        setDragging(false);

        if (accepts(event)) {
            event.preventDefault();
            onFiles(Array.from(event.dataTransfer?.files ?? []));
        }
    });

    useEffect(() => {
        if (!enabled) {
            return;
        }

        const over = (event: globalThis.DragEvent) => onDragOver(event);
        const leave = (event: globalThis.DragEvent) => onDragLeave(event);
        const drop = (event: globalThis.DragEvent) => onDrop(event);

        window.addEventListener('dragover', over);
        window.addEventListener('dragleave', leave);
        window.addEventListener('drop', drop);

        return () => {
            window.removeEventListener('dragover', over);
            window.removeEventListener('dragleave', leave);
            window.removeEventListener('drop', drop);
        };
    }, [enabled]);

    return dragging;
}
