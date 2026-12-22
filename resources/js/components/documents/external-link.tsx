import { router } from '@inertiajs/react';
import { Copy, Link2, Unlink } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { useProject } from '@/components/projects/project-context';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';
import { store, destroy } from '@/routes/projects/documents/link';
import type { ProjectFile } from '@/types';

export function ExternalLinkDialog({
    file,
    close,
}: {
    file: ProjectFile;
    close: () => void;
}) {
    const { project } = useProject();
    const [hours, setHours] = useState(24);
    const [busy, setBusy] = useState(false);
    const [, copy] = useClipboard();
    const input = useRef<HTMLInputElement>(null);
    const link = file.external_link;
    const params = { project: project.id, document: file.document_id! };
    function save() {
        setBusy(true);
        const options = {
            only: ['documents'],
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setBusy(false),
            onError: () =>
                toast.error('Could not update the link. Please try again.'),
        };
        if (link) {
            router.delete(destroy.url(params), {
                ...options,
                onSuccess: () => {
                    toast.success('Download link revoked');
                    close();
                },
            });
        } else {
            router.post(store.url(params), { hours }, options);
        }
    }
    return (
        <Dialog open onOpenChange={close}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <Link2 className="size-5" />
                        External download link
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {file.name}
                    </DialogDescription>
                </DialogHeader>
                <p className="text-sm">
                    Anyone with the link can download this file without signing
                    in. They won’t see the project or internal notes.
                </p>
                {file.original_name !== file.name && (
                    <p className="text-sm wrap-anywhere text-muted-foreground">
                        Download name · {file.original_name}
                    </p>
                )}
                {link ? (
                    <div className="min-w-0 space-y-2">
                        <div className="flex gap-2">
                            <Input
                                ref={input}
                                aria-label="Download link"
                                readOnly
                                value={link.url}
                                onFocus={(e) => e.target.select()}
                            />
                            <Button
                                disabled={busy}
                                onClick={async () => {
                                    if (await copy(link.url))
                                        toast.success('Link copied');
                                    else {
                                        input.current?.focus();
                                        input.current?.select();
                                        toast.info(
                                            'Select Copy to copy the link manually.',
                                        );
                                    }
                                }}
                            >
                                <Copy />
                                Copy
                            </Button>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Expires{' '}
                            {new Date(link.expires_at).toLocaleString('en-GB', {
                                dateStyle: 'medium',
                                timeStyle: 'short',
                            })}{' '}
                            (local time)
                        </p>
                    </div>
                ) : (
                    <label className="grid gap-2 text-sm font-medium">
                        Link expires after
                        <select
                            className="h-9 rounded-md border bg-background px-2"
                            value={hours}
                            onChange={(e) => setHours(Number(e.target.value))}
                        >
                            <option value={1}>1 hour</option>
                            <option value={24}>24 hours</option>
                            <option value={168}>7 days</option>
                            <option value={720}>30 days</option>
                        </select>
                    </label>
                )}
                <DialogFooter>
                    <Button variant="outline" onClick={close}>
                        {link ? 'Done' : 'Cancel'}
                    </Button>
                    <Button
                        variant={link ? 'destructive' : 'default'}
                        disabled={busy}
                        onClick={save}
                    >
                        {link ? (
                            <>
                                <Unlink />
                                Revoke link
                            </>
                        ) : (
                            <>
                                <Link2 />
                                Create link
                            </>
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
