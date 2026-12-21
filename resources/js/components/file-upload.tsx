import { usePage } from '@inertiajs/react';
import { FileText, Upload } from 'lucide-react';
import type { DragEvent, ReactNode } from 'react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

export type UploadProgress = {
    name: string;
    percent: number;
    remaining: number;
};

export type UploadCallbacks = {
    onProgress: (percent: number) => void;
    onFinish: () => void;
};

export type FileUpload = {
    input: ReactNode;
    openPicker: () => void;
    dragging: boolean;
    dragProps: {
        onDragOver: (event: DragEvent) => void;
        onDragLeave: () => void;
        onDrop: (event: DragEvent) => void;
    };
    progress: UploadProgress | null;
    uploadAll: (files: File[]) => void;
};

/**
 * Everything needed to add files to something: a hidden file input to
 * render, a way to open it, drag-and-drop handlers for a drop zone, and
 * progress while files go up. `send` uploads a single file.
 */
export function useFileUpload(
    send: (file: File, callbacks: UploadCallbacks) => void,
): FileUpload {
    const { maxUploadMegabytes } = usePage<{ maxUploadMegabytes: number }>()
        .props;
    const inputRef = useRef<HTMLInputElement>(null);
    const queue = useRef<File[]>([]);
    const uploading = useRef(false);
    const [dragging, setDragging] = useState(false);
    const [progress, setProgress] = useState<UploadProgress | null>(null);

    // Inertia runs one request at a time, so send files one after another.
    const uploadAll = (files: File[]) => {
        const tooBig = files.filter(
            (file) => file.size > maxUploadMegabytes * 1024 * 1024,
        );

        tooBig.forEach((file) =>
            toast.error(
                `${file.name} is larger than ${maxUploadMegabytes} MB.`,
            ),
        );

        queue.current.push(...files.filter((file) => !tooBig.includes(file)));

        const next = () => {
            const file = queue.current.shift();
            uploading.current = file !== undefined;

            if (!file) {
                setProgress(null);

                return;
            }

            setProgress({
                name: file.name,
                percent: 0,
                remaining: queue.current.length,
            });
            send(file, {
                onProgress: (percent) =>
                    setProgress((current) =>
                        current ? { ...current, percent } : current,
                    ),
                onFinish: next,
            });
        };

        // Files added while others go up wait their turn.
        if (!uploading.current) {
            next();
        }
    };

    return {
        input: (
            <input
                ref={inputRef}
                type="file"
                multiple
                className="hidden"
                onChange={(event) => {
                    uploadAll(Array.from(event.target.files ?? []));
                    event.target.value = '';
                }}
            />
        ),
        openPicker: () => inputRef.current?.click(),
        dragging,
        dragProps: {
            onDragOver: (event) => {
                event.preventDefault();
                setDragging(true);
            },
            onDragLeave: () => setDragging(false),
            onDrop: (event) => {
                event.preventDefault();
                setDragging(false);
                uploadAll(Array.from(event.dataTransfer.files));
            },
        },
        progress,
        uploadAll,
    };
}

/** Which file is going up, and how far it has got. */
export function UploadProgressBar({
    progress,
}: {
    progress: UploadProgress | null;
}) {
    if (!progress) {
        return null;
    }

    return (
        <div className="flex items-center gap-3 rounded-md border px-3 py-2 text-xs">
            <Upload className="size-4 shrink-0 animate-pulse text-muted-foreground" />
            <span className="min-w-0 flex-1 truncate">
                Uploading {progress.name}
                {progress.remaining > 0 &&
                    ` (${progress.remaining} more queued)`}
            </span>
            <div className="h-1.5 w-24 overflow-hidden rounded-full bg-muted">
                <div
                    className="h-full rounded-full bg-primary transition-[width]"
                    style={{ width: `${progress.percent}%` }}
                />
            </div>
        </div>
    );
}

/** A small preview for images, a file icon for everything else. */
export function FileThumbnail({
    name,
    previewUrl,
}: {
    name: string;
    previewUrl: string | null;
}) {
    const [broken, setBroken] = useState(false);
    const extension = name.includes('.')
        ? name.split('.').pop()?.slice(0, 4).toUpperCase()
        : null;

    if (previewUrl && !broken) {
        return (
            <a
                href={previewUrl}
                target="_blank"
                rel="noreferrer"
                className="shrink-0"
            >
                <img
                    src={previewUrl}
                    alt=""
                    loading="lazy"
                    className="size-9 rounded border object-cover"
                    onError={() => setBroken(true)}
                />
            </a>
        );
    }

    return (
        <span className="flex size-9 shrink-0 flex-col items-center justify-center rounded border bg-muted/50 text-muted-foreground">
            <FileText className="size-4" />
            {extension && (
                <span className="text-[8px] leading-none font-semibold">
                    {extension}
                </span>
            )}
        </span>
    );
}
