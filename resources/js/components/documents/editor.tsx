import { router } from '@inertiajs/react';
import {
    Folder,
    Shield,
    FileSignature,
    Wallet,
    Award,
    Users,
    Image,
    Briefcase,
    Check,
    Plus,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ColorSwatches } from '@/components/projects/color-swatches';
import { useProject } from '@/components/projects/project-context';
import { TagBadge } from '@/components/tasks/tag-badge';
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
import { PROJECT_COLORS } from '@/lib/tasks';
import { store, update, destroy } from '@/routes/projects/document-labels';
import { bulk } from '@/routes/projects/documents';
import type { DocumentLabel, ProjectFile } from '@/types';

const icons = {
    folder: Folder,
    shield: Shield,
    contract: FileSignature,
    finance: Wallet,
    certificate: Award,
    people: Users,
    image: Image,
    briefcase: Briefcase,
};
export function CategoryIcon({ label }: { label: DocumentLabel }) {
    const Icon = icons[label.icon as keyof typeof icons] ?? Folder;
    return <Icon className="size-4 shrink-0" color={label.color} />;
}

const selectStyle = 'h-9 w-full rounded-md border bg-background px-2 text-sm';
const visits = {
    only: ['documents', 'documentLabels'],
    preserveScroll: true,
    onError: (errors: Record<string, string>) =>
        toast.error(Object.values(errors)[0]),
};

export type LabelTarget = {
    kind: DocumentLabel['kind'];
    label?: DocumentLabel;
};
export function LabelEditor({
    target: { kind, label },
    onCreated,
    close,
}: {
    target: LabelTarget;
    onCreated?: (label: DocumentLabel) => void;
    close: () => void;
}) {
    const { project } = useProject();
    const [name, setName] = useState(label?.name ?? '');
    const [color, setColor] = useState(label?.color ?? PROJECT_COLORS[0]);
    const [icon, setIcon] = useState(label?.icon ?? 'folder');
    const [busy, setBusy] = useState(false);
    const options = {
        ...visits,
        onSuccess: close,
        onFinish: () => setBusy(false),
    };
    return (
        <Dialog open onOpenChange={close}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {label ? 'Edit' : 'New'} {kind}
                    </DialogTitle>
                    <DialogDescription>
                        For documents in {project.name}. Visible to clients on
                        shared documents.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setBusy(true);
                        const data = {
                            kind,
                            name,
                            color,
                            icon: kind === 'category' ? icon : null,
                        };
                        if (label)
                            router.patch(
                                update.url({
                                    project: project.id,
                                    documentLabel: label.id,
                                }),
                                data,
                                options,
                            );
                        else
                            router.post(
                                store.url({ project: project.id }),
                                data,
                                {
                                    ...options,
                                    onSuccess: ({ props }) => {
                                        const created = (
                                            props.documentLabels as DocumentLabel[]
                                        ).find(
                                            (l) =>
                                                l.kind === kind &&
                                                l.name === name.trim(),
                                        );
                                        if (created) onCreated?.(created);
                                        close();
                                    },
                                },
                            );
                    }}
                >
                    <Input
                        aria-label="Name"
                        required
                        maxLength={60}
                        placeholder={
                            kind === 'category' ? 'Insurance' : 'Provider name'
                        }
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                    />
                    <ColorSwatches value={color} onChange={setColor} />
                    {kind === 'category' && (
                        <div className="flex flex-wrap gap-1">
                            {Object.entries(icons).map(([key, Icon]) => (
                                <Button
                                    key={key}
                                    type="button"
                                    variant={
                                        key === icon ? 'secondary' : 'ghost'
                                    }
                                    aria-pressed={key === icon}
                                    aria-label={key}
                                    size="icon"
                                    onClick={() => setIcon(key)}
                                >
                                    <Icon color={color} />
                                </Button>
                            ))}
                        </div>
                    )}
                    <DialogFooter>
                        {label && (
                            <Button
                                className="mr-auto"
                                type="button"
                                variant="destructive"
                                disabled={busy}
                                onClick={() => {
                                    if (
                                        confirm(
                                            'Remove this ' +
                                                kind +
                                                ' from all documents? Files will be kept.',
                                        )
                                    ) {
                                        setBusy(true);
                                        router.delete(
                                            destroy.url({
                                                project: project.id,
                                                documentLabel: label.id,
                                            }),
                                            options,
                                        );
                                    }
                                }}
                            >
                                Delete
                            </Button>
                        )}
                        <Button type="button" variant="outline" onClick={close}>
                            Cancel
                        </Button>
                        <Button disabled={busy || !name.trim()}>
                            Save {kind}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function TagChoices({
    tags,
    ids,
    change,
}: {
    tags: DocumentLabel[];
    ids: number[];
    change: (ids: number[]) => void;
}) {
    return (
        <div className="flex flex-wrap gap-2">
            {tags.map((tag) => (
                <button
                    type="button"
                    key={tag.id}
                    aria-pressed={ids.includes(tag.id)}
                    className="flex max-w-full items-center gap-1 rounded-full border p-1 aria-pressed:border-foreground"
                    onClick={() =>
                        change(
                            ids.includes(tag.id)
                                ? ids.filter((id) => id !== tag.id)
                                : [...ids, tag.id],
                        )
                    }
                >
                    {ids.includes(tag.id) && <Check className="size-3" />}
                    <TagBadge tag={tag} />
                </button>
            ))}
        </div>
    );
}

export function DocumentEditor({
    files,
    labels,
    close,
}: {
    files: ProjectFile[];
    labels: DocumentLabel[];
    close: () => void;
}) {
    const { project, members } = useProject();
    const single = files.length === 1 ? files[0] : null;
    const [name, setName] = useState(single?.name ?? '');
    const [category, setCategory] = useState(
        single ? String(single.category_id ?? 0) : 'keep',
    );
    const [tags, setTags] = useState(single?.tag_ids ?? []);
    const [mode, setMode] = useState(single ? 'replace' : 'add');
    const [expiry, setExpiry] = useState(single?.expires_on ?? '');
    const [editDate, setEditDate] = useState(false);
    const [days, setDays] = useState(
        single ? String(single.remind_days ?? 0) : 'keep',
    );
    const [renewalMode, setRenewalMode] = useState(
        single?.renewal_mode ?? 'email',
    );
    const [notes, setNotes] = useState(single?.notes ?? '');
    const [recipient, setRecipient] = useState(
        String(single?.remind_user_id ?? ''),
    );
    const [target, setTarget] = useState<LabelTarget | null>(null);
    const [busy, setBusy] = useState(false);
    const staff = members.filter(
        (m) =>
            !m.isClient &&
            files.every(
                (f) =>
                    !f.restricted || m.isOwner || f.member_ids?.includes(m.id),
            ),
    );
    const validRecipient = staff.some((m) => String(m.id) === recipient);
    function save() {
        setBusy(true);
        router.patch(
            bulk.url({ project: project.id }),
            {
                ids: files.map((f) => f.document_id),
                ...(single ? { notes } : {}),
                ...(single && name !== single.name
                    ? {
                          display_name:
                              name.trim() === single.original_name
                                  ? null
                                  : name,
                      }
                    : {}),
                ...(category !== 'keep' &&
                category !== String(single?.category_id ?? 'keep')
                    ? { category_id: Number(category) || null }
                    : {}),
                ...(tags.length || mode === 'replace'
                    ? { tag_ids: tags, tag_mode: mode }
                    : {}),
                ...(single || editDate ? { expires_on: expiry || null } : {}),
                ...(days === 'keep'
                    ? {}
                    : {
                          renewal_mode: renewalMode,
                          remind_days: Number(days) || null,
                          remind_user_id: Number(days)
                              ? Number(recipient)
                              : null,
                      }),
            },
            {
                ...visits,
                onSuccess: () => {
                    toast.success(
                        single ? 'Document updated' : 'Documents updated',
                    );
                    close();
                },
                onFinish: () => setBusy(false),
            },
        );
    }
    return (
        <Dialog open onOpenChange={close}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {single
                            ? 'Edit document'
                            : 'Edit ' + files.length + ' documents'}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {single
                            ? single.original_name
                            : 'Only selected changes apply to these documents.'}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4 text-sm"
                    onSubmit={(e) => {
                        e.preventDefault();
                        save();
                    }}
                >
                    {single && (
                        <label className="grid gap-1">
                            Display name
                            <Input
                                maxLength={255}
                                value={name}
                                placeholder={single.original_name}
                                onChange={(e) => setName(e.target.value)}
                            />
                        </label>
                    )}
                    <div className="flex items-end gap-2">
                        <label className="grid min-w-0 flex-1 gap-1">
                            Category
                            <select
                                className={selectStyle}
                                aria-label="Category"
                                value={category}
                                onChange={(e) => setCategory(e.target.value)}
                            >
                                {!single && (
                                    <option value="keep">
                                        Keep existing categories
                                    </option>
                                )}
                                <option value="0">Uncategorised</option>
                                {labels
                                    .filter((l) => l.kind === 'category')
                                    .map((l) => (
                                        <option key={l.id} value={l.id}>
                                            {l.name}
                                        </option>
                                    ))}
                            </select>
                        </label>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            aria-label="New category"
                            onClick={() => setTarget({ kind: 'category' })}
                        >
                            <Plus />
                        </Button>
                    </div>
                    <div className="space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            Tags
                            {!single && (
                                <select
                                    className={selectStyle + ' max-w-44'}
                                    aria-label="Tag action"
                                    value={mode}
                                    onChange={(e) => setMode(e.target.value)}
                                >
                                    <option value="add">Add tags</option>
                                    <option value="remove">Remove tags</option>
                                    <option value="replace">
                                        Replace all tags
                                    </option>
                                </select>
                            )}
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => setTarget({ kind: 'tag' })}
                            >
                                <Plus /> New tag
                            </Button>
                        </div>
                        <TagChoices
                            tags={labels.filter((l) => l.kind === 'tag')}
                            ids={tags}
                            change={setTags}
                        />
                        {!single && mode === 'replace' && !tags.length && (
                            <p className="text-destructive">
                                This will clear all tags.
                            </p>
                        )}
                    </div>
                    {!single && (
                        <label className="flex gap-2">
                            <input
                                type="checkbox"
                                checked={editDate}
                                onChange={(e) => setEditDate(e.target.checked)}
                            />
                            Change expiry dates
                        </label>
                    )}
                    {(single || editDate) && (
                        <label className="grid gap-1">
                            Expiry date
                            <Input
                                type="date"
                                value={expiry}
                                onChange={(e) => {
                                    setExpiry(e.target.value);
                                    if (!e.target.value) setDays('0');
                                }}
                            />
                        </label>
                    )}
                    {!single && editDate && !expiry && (
                        <p className="text-destructive">
                            This will clear expiry dates and reminders.
                        </p>
                    )}
                    <label className="grid gap-1">
                        Renewal schedule
                        <select
                            className={selectStyle}
                            aria-label="Renewal schedule"
                            value={days}
                            onChange={(e) => setDays(e.target.value)}
                            disabled={Boolean((single || editDate) && !expiry)}
                        >
                            {!single && (
                                <option value="keep">
                                    Keep existing reminders
                                </option>
                            )}
                            <option value="0">Off</option>
                            {[1, 7, 14, 30, 60, 90].map((n) => (
                                <option key={n} value={n}>
                                    {n} {n === 1 ? 'day' : 'days'} before expiry
                                </option>
                            ))}
                        </select>
                    </label>
                    {(single || editDate) && !expiry && (
                        <p className="text-xs text-muted-foreground">
                            Set an expiry date to schedule an email or task.
                        </p>
                    )}
                    {Number(days) > 0 && (
                        <>
                            <label className="grid gap-1">
                                Renewal action
                                <select
                                    aria-label="Renewal action"
                                    className={selectStyle}
                                    value={renewalMode}
                                    onChange={(e) =>
                                        setRenewalMode(
                                            e.target
                                                .value as typeof renewalMode,
                                        )
                                    }
                                >
                                    <option value="email">
                                        Email reminder
                                    </option>
                                    <option value="task">Create a task</option>
                                    <option value="both">
                                        Email and create a task
                                    </option>
                                </select>
                            </label>
                            <label className="grid gap-1">
                                {renewalMode === 'email'
                                    ? 'Send to'
                                    : 'Assign to'}
                                <select
                                    required
                                    className={selectStyle}
                                    aria-label={
                                        renewalMode === 'email'
                                            ? 'Send to'
                                            : 'Assign to'
                                    }
                                    value={validRecipient ? recipient : ''}
                                    onChange={(e) =>
                                        setRecipient(e.target.value)
                                    }
                                >
                                    <option value="">
                                        Choose a team member
                                    </option>
                                    {staff.map((m) => (
                                        <option key={m.id} value={m.id}>
                                            {m.name}
                                        </option>
                                    ))}
                                </select>
                                <span className="text-xs text-muted-foreground">
                                    Checked daily at 08:00 UTC. If the window
                                    has started, the next check will run it.
                                    Expired documents are skipped.
                                </span>
                            </label>
                            {renewalMode !== 'email' && (
                                <p className="text-xs text-muted-foreground">
                                    One task per expiry date, due on that date.{' '}
                                    {project.hidden_from_clients
                                        ? 'The title includes the document name.'
                                        : 'Clients can see the task and its due date. The file name and link stay out of the public task text.'}{' '}
                                    Existing tasks are kept when you change the
                                    schedule.
                                </p>
                            )}
                        </>
                    )}
                    {single && (
                        <label className="grid gap-1">
                            Internal notes
                            <textarea
                                className="min-h-20 rounded-md border bg-transparent p-2"
                                value={notes}
                                maxLength={5000}
                                onChange={(e) => setNotes(e.target.value)}
                                placeholder="Only visible to the team"
                            />
                        </label>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            Cancel
                        </Button>
                        <Button disabled={busy}>Save changes</Button>
                    </DialogFooter>
                </form>
                {target && (
                    <LabelEditor
                        target={target}
                        onCreated={(label) => {
                            if (label.kind === 'category')
                                setCategory(String(label.id));
                            else setTags((prev) => [...prev, label.id]);
                        }}
                        close={() => setTarget(null)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
