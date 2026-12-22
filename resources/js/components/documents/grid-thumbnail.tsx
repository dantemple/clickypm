import {
    FileArchive,
    FileSpreadsheet,
    FileText,
    FileVideo,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ProjectFile } from '@/types';

// Limit simultaneous PDF downloads and workers when a large library opens.
let queue = Promise.resolve();

function PdfCover({ url }: { url: string }) {
    const ref = useRef<HTMLCanvasElement>(null);
    useEffect(() => {
        const canvas = ref.current;
        if (!canvas) return;
        let cancelled = false;
        let stop: (() => void) | undefined;
        const observer = new IntersectionObserver((entries) => {
            if (!entries.some((entry) => entry.isIntersecting)) return;
            observer.disconnect();
            queue = queue
                .then(async () => {
                    if (cancelled) return;
                    const { renderCover } = await import('./pdf-preview');
                    if (cancelled) return;
                    const job = renderCover(url, canvas);
                    stop = job.cancel;
                    await job.done;
                })
                .catch(() => {
                    /* The file type remains visible when a PDF cannot be rendered. */
                });
        });
        observer.observe(canvas);
        return () => {
            cancelled = true;
            observer.disconnect();
            stop?.();
        };
    }, [url]);
    return (
        <canvas
            ref={ref}
            className="absolute inset-0 m-auto h-[90%] w-auto max-w-[94%] object-contain drop-shadow-sm"
        />
    );
}

export function GridThumbnail({
    file,
    open,
}: {
    file: ProjectFile;
    open: () => void;
}) {
    const [broken, setBroken] = useState(false);
    const name = file.original_name ?? file.name;
    const ext = name.includes('.')
        ? name.split('.').pop()?.slice(0, 6).toUpperCase()
        : 'FILE';
    const [Icon, color] = /^(CSV|XLSX?|ODS)$/.test(ext ?? '')
        ? [FileSpreadsheet, 'text-emerald-600']
        : file.pdf_url
          ? [FileText, 'text-red-500']
          : /^(ZIP|RAR|7Z)$/.test(ext ?? '')
            ? [FileArchive, 'text-amber-600']
            : /^(MOV|MP4|AVI)$/.test(ext ?? '')
              ? [FileVideo, 'text-violet-500']
              : [FileText, 'text-blue-500'];
    return (
        <button
            type="button"
            aria-label={'Preview ' + file.name}
            onClick={open}
            className="relative flex h-40 w-full shrink-0 flex-col items-center justify-center gap-2 overflow-hidden border-b bg-muted/60 hover:bg-muted"
        >
            {file.preview_url && !broken ? (
                <img
                    loading="lazy"
                    alt=""
                    src={file.preview_url}
                    className="size-full object-contain"
                    onError={() => setBroken(true)}
                />
            ) : (
                <>
                    <Icon className={'size-12 ' + color} strokeWidth={1.4} />
                    <span className="text-xs font-semibold tracking-wide text-muted-foreground">
                        {ext}
                    </span>
                    {file.pdf_url && <PdfCover url={file.pdf_url} />}
                </>
            )}
        </button>
    );
}
