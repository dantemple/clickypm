import {
    ChevronLeft,
    ChevronRight,
    LoaderCircle,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';
import {
    getDocument,
    GlobalWorkerOptions,
    type PDFDocumentProxy,
    type RenderTask,
} from 'pdfjs-dist';
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';

GlobalWorkerOptions.workerSrc = workerUrl;

export default function PdfPreview({ url }: { url: string }) {
    const [pdf, setPdf] = useState<PDFDocumentProxy | null>(null);
    const [error, setError] = useState('');
    const [page, setPage] = useState(1);
    const [zoom, setZoom] = useState(1);

    useEffect(() => {
        let active = true;
        const job = getDocument({ url, useSystemFonts: true });
        job.onPassword = () => {
            if (active)
                setError(
                    'This PDF needs a password. Download it to open it locally.',
                );
        };
        job.promise
            .then((doc) => {
                if (active) setPdf(doc);
            })
            .catch(() => {
                if (active)
                    setError(
                        'PDF preview unavailable. Try downloading the file.',
                    );
            });
        return () => {
            active = false;
            void job.destroy();
        };
    }, [url]);

    if (error)
        return (
            <p className="p-6 text-center text-sm text-muted-foreground">
                {error}
            </p>
        );
    if (!pdf)
        return (
            <div
                className="flex items-center justify-center gap-2 py-12 text-sm"
                role="status"
            >
                <LoaderCircle className="size-4 animate-spin" />
                Loading PDF…
            </div>
        );
    return (
        <>
            <div className="flex items-center justify-between border-b bg-background p-1 text-xs">
                <div className="flex items-center gap-1">
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Previous page"
                        disabled={page === 1}
                        onClick={() => setPage(page - 1)}
                    >
                        <ChevronLeft />
                    </Button>
                    <span aria-live="polite">
                        {page} / {pdf.numPages}
                    </span>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Next page"
                        disabled={page === pdf.numPages}
                        onClick={() => setPage(page + 1)}
                    >
                        <ChevronRight />
                    </Button>
                </div>
                <div className="flex items-center gap-1">
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Zoom out"
                        disabled={zoom <= 1}
                        onClick={() => setZoom(zoom - 0.5)}
                    >
                        <ZoomOut />
                    </Button>
                    {zoom * 100}%
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Zoom in"
                        disabled={zoom >= 3}
                        onClick={() => setZoom(zoom + 0.5)}
                    >
                        <ZoomIn />
                    </Button>
                </div>
            </div>
            <PdfPage key={page} pdf={pdf} page={page} zoom={zoom} />
        </>
    );
}

function PdfPage({
    pdf,
    page,
    zoom,
}: {
    pdf: PDFDocumentProxy;
    page: number;
    zoom: number;
}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        let active = true;
        let render: RenderTask | undefined;
        pdf.getPage(page)
            .then((source) => {
                const target = canvas.current;
                if (!active || !target) return;
                const base = source.getViewport({ scale: 1 });
                // Bound canvas memory even for oversized plans and scans.
                const scale = Math.min(
                    (1600 * zoom) / base.width,
                    3500 / Math.max(base.width, base.height),
                );
                const viewport = source.getViewport({ scale });
                target.width = Math.ceil(viewport.width);
                target.height = Math.ceil(viewport.height);
                render = source.render({ canvas: target, viewport });
                return render.promise;
            })
            .catch(() => {
                if (active) setFailed(true);
            });
        return () => {
            active = false;
            render?.cancel();
        };
    }, [pdf, page, zoom]);
    if (failed)
        return (
            <p className="p-4 text-sm">
                Couldn’t render this page. Download the PDF to read it.
            </p>
        );
    return (
        <div
            className="max-h-[52dvh] overflow-auto p-2"
            tabIndex={0}
            aria-label="PDF page"
        >
            <canvas
                ref={canvas}
                className="block max-w-none bg-white shadow-sm"
                style={{ width: zoom * 100 + '%' }}
                aria-label={'Page ' + page}
            />
        </div>
    );
}

// Draw onto a detached canvas so a failed render keeps the file type fallback.
export function renderCover(url: string, canvas: HTMLCanvasElement) {
    const job = getDocument({ url, useSystemFonts: true });
    let cancelled = false;
    function cancel() {
        if (!cancelled) {
            cancelled = true;
            void job.destroy();
        }
    }
    job.onPassword = cancel;
    const done = job.promise
        .then(async (pdf) => {
            const page = await pdf.getPage(1);
            if (cancelled) return;
            const base = page.getViewport({ scale: 1 });
            const viewport = page.getViewport({
                scale: Math.min(560 / base.width, 320 / base.height),
            });
            const image = document.createElement('canvas');
            image.width = Math.ceil(viewport.width);
            image.height = Math.ceil(viewport.height);
            await page.render({ canvas: image, viewport }).promise;
            if (cancelled) return;
            canvas.width = image.width;
            canvas.height = image.height;
            canvas.getContext('2d')?.drawImage(image, 0, 0);
        })
        .finally(cancel);
    return { done, cancel };
}
