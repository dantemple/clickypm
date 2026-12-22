import { router, usePage } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Download,
    History,
    Users,
    Upload,
    Activity,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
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
import { formatDateTime, formatFileSize } from '@/lib/tasks';
import { archive, access } from '@/routes/projects/documents';
import { store } from '@/routes/projects/documents/versions';
import type { ProjectFile } from '@/types';

const options = {
    only: ['documents'],
    preserveScroll: true,
    preserveState: true,
    onError: (errors: Record<string, string>) =>
        toast.error(Object.values(errors)[0]),
};

export function archiveDocument(
    project: number,
    file: ProjectFile,
    close?: () => void,
) {
    if (
        !file.archived_at &&
        !confirm(
            'Archive “' +
                file.name +
                '”? This pauses renewals, ends client sharing and revokes the external link.',
        )
    )
        return;
    router.patch(
        archive.url({ project, document: file.document_id! }),
        { archived: !file.archived_at },
        {
            ...options,
            onSuccess: () => {
                toast.success(
                    file.archived_at
                        ? 'Document returned to active files'
                        : 'Document archived',
                );
                close?.();
            },
        },
    );
}

export function Lifecycle({
    file,
    close,
}: {
    file: ProjectFile;
    close: () => void;
}) {
    const { project } = useProject();
    const [dialog, setDialog] = useState<'replace' | 'access' | null>(null);
    return (
        <div className="space-y-4 border-t pt-4">
            <div className="flex flex-wrap gap-2">
                {!file.archived_at && (
                    <Button size="sm" onClick={() => setDialog('replace')}>
                        <Upload />
                        Upload new version
                    </Button>
                )}
                {!file.archived_at && file.can_manage_access && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setDialog('access')}
                    >
                        <Users />
                        Manage access
                    </Button>
                )}
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => archiveDocument(project.id, file, close)}
                >
                    {file.archived_at ? (
                        <>
                            <ArchiveRestore />
                            Unarchive
                        </>
                    ) : (
                        <>
                            <Archive />
                            Archive
                        </>
                    )}
                </Button>
            </div>
            {dialog === 'replace' && (
                <ReplaceDialog file={file} close={() => setDialog(null)} />
            )}
            {dialog === 'access' && (
                <AccessDialog file={file} close={() => setDialog(null)} />
            )}
            <details className="border-t pt-4">
                <summary className="cursor-pointer font-medium">
                    <History className="mr-1 inline size-4" /> Version history ·{' '}
                    {file.version}
                </summary>
                <div className="mt-2 divide-y">
                    <div className="py-2">
                        <p className="wrap-anywhere">
                            v{file.version} · {file.original_name} · Current
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {file.user?.name} ·{' '}
                            {formatDateTime(file.created_at)}
                        </p>
                    </div>
                    {file.versions?.map((v) => (
                        <a
                            key={v.id}
                            href={v.url}
                            className="flex items-center justify-between gap-2 py-2 hover:underline"
                        >
                            <span className="min-w-0 wrap-anywhere">
                                v{v.version} · {v.name}
                                <span className="block text-xs text-muted-foreground">
                                    {v.user ?? 'Former member'} ·{' '}
                                    {formatDateTime(v.uploaded_at)} ·{' '}
                                    {formatFileSize(v.size)}
                                    {v.expires_on &&
                                        ' · Expiry ' + v.expires_on}
                                </span>
                            </span>
                            <Download className="size-4 shrink-0" />
                        </a>
                    ))}
                </div>
            </details>
            <details className="border-t pt-4">
                <summary className="cursor-pointer font-medium">
                    <Activity className="mr-1 inline size-4" /> Activity
                </summary>
                <ol className="mt-2 divide-y">
                    {file.events?.map((e) => (
                        <li className="py-2" key={e.id}>
                            {e.action}
                            <span className="block text-xs text-muted-foreground">
                                {e.user ?? 'System'} · {formatDateTime(e.at)}
                            </span>
                        </li>
                    ))}
                </ol>
                {!file.events?.length && (
                    <p className="mt-2 text-muted-foreground">
                        No activity recorded yet.
                    </p>
                )}
            </details>
        </div>
    );
}

function ReplaceDialog({
    file,
    close,
}: {
    file: ProjectFile;
    close: () => void;
}) {
    const { project, statuses } = useProject();
    const [version] = useState(file.version);
    const [replacement, setReplacement] = useState<File | null>(null);
    const [expiry, setExpiry] = useState(file.expires_on ?? '');
    const [complete, setComplete] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const task = file.renewals?.find(
        (t) => !t.done && t.expires_on === file.expires_on,
    );
    return (
        <Dialog open onOpenChange={close}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Upload new version</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {file.name} · v{version} will stay in version history.
                        Categories, tags and access carry over. External links
                        will be revoked.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4 text-sm"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!replacement) return;
                        setBusy(true);
                        router.post(
                            store.url({
                                project: project.id,
                                document: file.document_id!,
                            }),
                            {
                                file: replacement,
                                version,
                                expires_on: expiry || null,
                                complete_task_id: complete ? task?.id : null,
                            },
                            {
                                ...options,
                                only: ['documents', 'tasks'],
                                forceFormData: true,
                                onError: (errors) =>
                                    setError(Object.values(errors)[0]),
                                onSuccess: () => {
                                    toast.success('New version uploaded');
                                    close();
                                },
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    {!file.team_only && (
                        <p className="rounded-md bg-muted p-3">
                            Clients will see the new file immediately. Previous
                            versions stay private.
                        </p>
                    )}
                    <label className="grid gap-1">
                        Replacement file
                        <Input
                            required
                            type="file"
                            onChange={(e) =>
                                setReplacement(e.target.files?.[0] ?? null)
                            }
                        />
                    </label>
                    <label className="grid gap-1">
                        New expiry date
                        <Input
                            type="date"
                            value={expiry}
                            onChange={(e) => setExpiry(e.target.value)}
                        />
                    </label>
                    {file.remind_days && (
                        <p className="text-muted-foreground">
                            {expiry
                                ? 'The renewal schedule follows the expiry date.'
                                : 'Clearing the date turns off renewals.'}
                        </p>
                    )}
                    {task && statuses.some((s) => s.is_done) && (
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={complete}
                                onChange={(e) => setComplete(e.target.checked)}
                            />
                            Complete renewal task · {task.title}
                        </label>
                    )}
                    {error && (
                        <p role="alert" className="text-destructive">
                            {error}
                        </p>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            Cancel
                        </Button>
                        <Button disabled={busy || !replacement}>
                            {busy ? 'Uploading…' : 'Upload version'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function AccessDialog({
    file,
    close,
}: {
    file: ProjectFile;
    close: () => void;
}) {
    const { project, members } = useProject();
    const me = usePage().props.auth.user.id;
    const [restricted, setRestricted] = useState(!!file.restricted);
    const [ids, setIds] = useState(file.member_ids ?? []);
    const [busy, setBusy] = useState(false);
    const staff = members.filter((m) => !m.isClient);
    const allowed = staff.filter(
        (m) => m.id === me || m.isOwner || ids.includes(m.id),
    );
    return (
        <Dialog open onOpenChange={close}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Manage access</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {file.name} · Access applies to all versions.
                    </DialogDescription>
                </DialogHeader>
                <label className="flex items-center gap-2 text-sm font-medium">
                    <input
                        type="checkbox"
                        checked={restricted}
                        onChange={(e) => setRestricted(e.target.checked)}
                    />
                    Restrict to selected team members
                </label>
                {restricted ? (
                    <>
                        <p className="text-sm text-muted-foreground">
                            You and the workspace owner retain access. Selected
                            members can edit this document. Client sharing and
                            external links will be disabled. Existing project
                            tasks keep their current visibility.
                        </p>
                        <div className="max-h-60 space-y-2 overflow-y-auto rounded-md border p-3">
                            {staff.map((m) => (
                                <label
                                    key={m.id}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <input
                                        type="checkbox"
                                        checked={allowed.includes(m)}
                                        disabled={m.id === me || m.isOwner}
                                        onChange={(e) =>
                                            setIds(
                                                e.target.checked
                                                    ? [...ids, m.id]
                                                    : ids.filter(
                                                          (id) => id !== m.id,
                                                      ),
                                            )
                                        }
                                    />
                                    {m.name}
                                    {m.isOwner
                                        ? ' (owner)'
                                        : m.id === me
                                          ? ' (you)'
                                          : ''}
                                </label>
                            ))}
                        </div>
                        {file.remind_user_id &&
                            !allowed.some(
                                (m) => m.id === file.remind_user_id,
                            ) && (
                                <p className="text-sm text-destructive">
                                    Removing the renewal recipient also turns
                                    off renewals.
                                </p>
                            )}
                    </>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        Everyone on the internal team can open and edit this
                        document.
                    </p>
                )}
                <DialogFooter>
                    <Button variant="outline" onClick={close}>
                        Cancel
                    </Button>
                    <Button
                        disabled={busy}
                        onClick={() => {
                            setBusy(true);
                            router.patch(
                                access.url({
                                    project: project.id,
                                    document: file.document_id!,
                                }),
                                {
                                    restricted,
                                    members: restricted
                                        ? allowed
                                              .filter((m) => !m.isOwner)
                                              .map((m) => m.id)
                                        : [],
                                },
                                {
                                    ...options,
                                    onFinish: () => setBusy(false),
                                    onSuccess: () => {
                                        toast.success('Access updated');
                                        close();
                                    },
                                },
                            );
                        }}
                    >
                        Save access
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
