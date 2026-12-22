import { archiveDocument } from '@/components/documents/lifecycle';
import { Archive, ArchiveRestore, ChevronDown } from 'lucide-react';
import { ExternalLinkDialog } from '@/components/documents/external-link';
import { GridThumbnail } from '@/components/documents/grid-thumbnail';
import { router, usePage } from '@inertiajs/react';
import { DocumentDetails } from '@/components/documents/details';
import { useIsCompact } from '@/hooks/use-mobile';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import {
    Pencil,
    Plus,
    PanelLeft,
    LayoutGrid,
    List,
    Link2,
    SlidersHorizontal,
    Save,
    Check,
    Bell,
    Files,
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
import { toast } from 'sonner';
import {
    CategoryIcon,
    DocumentEditor,
    LabelEditor,
    type LabelTarget,
} from '@/components/documents/editor';
import { TagList } from '@/components/tasks/tag-badge';
import { Checkbox } from '@/components/ui/checkbox';
import {
    defaults,
    daysLeft,
    expiryOptions,
    sorts,
    kinds,
    filterFiles,
} from '@/lib/document-library';
import { cn } from '@/lib/utils';
import { saveViewSettings } from '@/lib/views';
import type {
    ProjectFile,
    ProjectView,
    DocumentLabel,
    LibrarySettings,
} from '@/types';

const SOURCES = {
    any: 'All sources',
    document: 'Project documents',
    attachment: 'Task attachments',
    screenshot: 'Comment screenshots',
};

/** The project's own documents, together with every file on its tasks. */
export function DocumentsView({
    files: incomingFiles,
    labels,
    view,
    maxUploadMegabytes,
    onOpenTask,
}: {
    files: ProjectFile[];
    labels: DocumentLabel[];
    view: ProjectView;
    maxUploadMegabytes: number;
    onOpenTask: (taskId: number, commentId?: number) => void;
}) {
    const { project, canEdit } = useProject();
    // The server enforces expiry. Retire badges and open copy dialogs on
    // the same schedule, even when no other project update comes through.
    const [now, setNow] = useState(() => Date.now());
    const files = incomingFiles.map((file) =>
        file.external_link && Date.parse(file.external_link.expires_at) <= now
            ? { ...file, external_link: null }
            : file,
    );
    const nextExpiry = files.reduce(
        (next, file) =>
            file.external_link
                ? Math.min(next, Date.parse(file.external_link.expires_at))
                : next,
        Infinity,
    );
    useEffect(() => {
        if (!Number.isFinite(nextExpiry)) return;
        // A 30-day link exceeds the maximum duration of a single timer.
        const timer = window.setTimeout(
            () => setNow(Date.now()),
            Math.min(2147483647, Math.max(0, nextExpiry - Date.now())),
        );
        return () => window.clearTimeout(timer);
    }, [nextExpiry, now]);
    const [search, setSearch] = useState('');
    const categories = labels.filter((l) => l.kind === 'category');
    const tags = labels.filter((l) => l.kind === 'tag');
    const saved = { ...defaults, ...view.settings.library };
    const [local, setLocal] = useState<LibrarySettings | null>(null);
    const settings = { ...(local ?? saved) };
    if (
        settings.category &&
        !categories.some((c) => c.id === settings.category)
    )
        settings.category = null;
    settings.tags = settings.tags.filter((id) => tags.some((t) => t.id === id));
    const changed = JSON.stringify(settings) !== JSON.stringify(saved);
    const compact = useIsCompact();
    const [sidebar, setSidebar] = useState(true);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const filtered =
        settings.category !== null ||
        settings.tags.length ||
        settings.kind !== 'any' ||
        settings.expiry !== 'any' ||
        settings.source !== 'any';
    const [target, setTarget] = useState<LabelTarget | null>(null);
    const { url } = usePage();
    const [detailId, setDetailId] = useState<string | null>(() => {
        const id = new URL(url, 'http://localhost').searchParams.get(
            'document',
        );
        return id ? 'document-' + id : null;
    });
    function selectFile(file: ProjectFile | null) {
        setDetailId(file?.id ?? null);
        const next = new URL(url, window.location.origin);
        if (file?.document_id)
            next.searchParams.set('document', String(file.document_id));
        else next.searchParams.delete('document');
        const path = next.pathname + next.search + next.hash;
        if (path !== url)
            router.replace({
                url: path,
                preserveState: true,
                preserveScroll: true,
            });
    }
    const detail = files.find((file) => file.id === detailId);
    const [linkId, setLinkId] = useState<string | null>(null);
    const sharing = files.find((file) => file.id === linkId);
    const grid = settings.layout === 'grid';
    const [editing, setEditing] = useState<ProjectFile[]>([]);
    const [selected, setSelected] = useState<number[]>([]);
    function change(fields: Partial<LibrarySettings>) {
        setSelected([]);
        setLocal({ ...settings, ...fields });
    }
    function reset() {
        setSearch('');
        change({ ...defaults, layout: settings.layout });
    }
    const today = new Date().toISOString().slice(0, 10);
    const [archiveOpen, setArchiveOpen] = useState(false);
    const archived = files.filter((f) => !!f.archived_at);
    const active = files.filter((f) => !f.archived_at);
    const library = archiveOpen ? archived : active;
    const visible = filterFiles(library, labels, settings, search, today);
    const editable = archiveOpen
        ? []
        : visible.filter((f) => f.document_id !== null);
    const checked = editable.filter((f) => selected.includes(f.document_id!));
    const upload = useFileUpload((file, callbacks) =>
        uploadDocument(
            project.id,
            file,
            callbacks,
            settings.category || null,
            settings.tags,
        ),
    );
    const privateUpload = useFileUpload((file, callbacks) =>
        uploadDocument(
            project.id,
            file,
            callbacks,
            settings.category || null,
            settings.tags,
            true,
        ),
    );
    const dragging = usePageDrop(upload.uploadAll, canEdit && !archiveOpen);

    const controls = (
        <>
            <Choice
                label="Source"
                options={SOURCES}
                value={settings.source}
                onChange={(source) => change({ source })}
            />
            <Choice
                label="File type"
                options={kinds}
                value={settings.kind}
                onChange={(kind) => change({ kind })}
            />
            <Choice
                label="Expiry"
                options={expiryOptions}
                value={settings.expiry}
                onChange={(expiry) => change({ expiry })}
            />
            <Choice
                label="Sort"
                options={sorts}
                value={settings.sort}
                onChange={(sort) => change({ sort })}
            />
            {(search || filtered) && (
                <Button size="sm" variant="ghost" onClick={reset}>
                    Clear filters
                </Button>
            )}
            {changed &&
                (JSON.stringify(saved) !== JSON.stringify(defaults) ||
                    !filtered) && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            setLocal(null);
                            setSearch('');
                            setFiltersOpen(false);
                            setSelected([]);
                        }}
                    >
                        Reset view
                    </Button>
                )}
            {changed && canEdit && (
                <Button
                    size="sm"
                    variant="outline"
                    title="Save layout, filters and sort for everyone"
                    onClick={() =>
                        saveViewSettings(
                            project.id,
                            view,
                            { library: settings },
                            () => {
                                setLocal(null);
                                setFiltersOpen(false);
                                toast.success(
                                    'Layout, filters and sort saved for everyone',
                                );
                            },
                        )
                    }
                >
                    <Save /> Save view
                </Button>
            )}
        </>
    );
    const navigation = (
        <aside className="shrink-0 space-y-3 text-sm lg:w-56 lg:overflow-y-auto lg:border-r lg:p-3">
            <Button
                size="sm"
                variant={
                    !archiveOpen && !filtered && !search ? 'secondary' : 'ghost'
                }
                className="w-full justify-start"
                onClick={() => {
                    setArchiveOpen(false);
                    reset();
                }}
            >
                <Files />
                All files
                <span className="ml-auto text-muted-foreground">
                    {active.length}
                </span>
            </Button>
            {canEdit && (
                <Button
                    size="sm"
                    variant={archiveOpen ? 'secondary' : 'ghost'}
                    className="w-full justify-start"
                    onClick={() => {
                        setArchiveOpen(true);
                        reset();
                    }}
                >
                    <Archive />
                    Archived
                    <span className="ml-auto text-muted-foreground">
                        {archived.length}
                    </span>
                </Button>
            )}
            {(['category', 'tag'] as const).map((kind) => (
                <section key={kind}>
                    <div className="flex items-center justify-between px-2 py-1 text-xs font-medium text-muted-foreground">
                        {kind === 'category'
                            ? 'Categories'
                            : 'Tags · match all'}
                        {canEdit && (
                            <Button
                                size="icon"
                                className="size-8 lg:size-6"
                                variant="ghost"
                                aria-label={'New ' + kind}
                                onClick={() => setTarget({ kind })}
                            >
                                <Plus />
                            </Button>
                        )}
                    </div>
                    {(kind === 'category' ? categories : tags).map((label) => {
                        const active =
                            kind === 'category'
                                ? settings.category === label.id
                                : settings.tags.includes(label.id);
                        return (
                            <div
                                key={label.id}
                                className="group flex items-center gap-1"
                            >
                                <Button
                                    size="sm"
                                    variant={active ? 'secondary' : 'ghost'}
                                    aria-pressed={active}
                                    className="min-w-0 flex-1 justify-start"
                                    onClick={() =>
                                        change(
                                            kind === 'category'
                                                ? {
                                                      category: active
                                                          ? null
                                                          : label.id,
                                                      source: 'any',
                                                  }
                                                : {
                                                      tags: active
                                                          ? settings.tags.filter(
                                                                (id) =>
                                                                    id !==
                                                                    label.id,
                                                            )
                                                          : [
                                                                ...settings.tags,
                                                                label.id,
                                                            ],
                                                      source: 'any',
                                                  },
                                        )
                                    }
                                >
                                    {kind === 'category' ? (
                                        <CategoryIcon label={label} />
                                    ) : (
                                        <span
                                            className="size-2 shrink-0 rounded-full"
                                            style={{
                                                backgroundColor: label.color,
                                            }}
                                        />
                                    )}
                                    <span className="truncate">
                                        {label.name}
                                    </span>
                                    {active && (
                                        <Check className="ml-auto size-3" />
                                    )}
                                </Button>
                                {canEdit && (
                                    <Button
                                        variant="ghost"
                                        className="size-8 text-muted-foreground lg:size-6"
                                        size="icon"
                                        aria-label={'Edit ' + label.name}
                                        onClick={() =>
                                            setTarget({
                                                kind,
                                                label,
                                            })
                                        }
                                    >
                                        <Pencil className="size-3" />
                                    </Button>
                                )}
                            </div>
                        );
                    })}
                    {kind === 'category' && (
                        <Button
                            variant={
                                settings.category === 0 ? 'secondary' : 'ghost'
                            }
                            size="sm"
                            className="w-full justify-start"
                            onClick={() =>
                                change({
                                    category: 0,
                                    source: 'any',
                                })
                            }
                        >
                            Uncategorised
                        </Button>
                    )}
                </section>
            ))}
        </aside>
    );
    return (
        <>
            <div className="flex flex-wrap items-center gap-2 border-b px-4 py-2">
                {compact ? (
                    <Button
                        size="sm"
                        variant={filtered ? 'secondary' : 'outline'}
                        aria-label="Filters and sort"
                        onClick={() => setFiltersOpen(true)}
                    >
                        <SlidersHorizontal />
                        Filters{filtered ? ' •' : ''}
                    </Button>
                ) : (
                    <Button
                        size="icon"
                        variant={sidebar ? 'secondary' : 'ghost'}
                        className="size-8"
                        aria-label="Toggle categories and tags"
                        aria-expanded={sidebar}
                        onClick={() => setSidebar(!sidebar)}
                    >
                        <PanelLeft />
                    </Button>
                )}
                <div className="relative min-w-0 flex-1 lg:max-w-60 lg:min-w-40">
                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        type="search"
                        value={search}
                        aria-label="Search files"
                        placeholder={compact ? 'Search' : 'Search files'}
                        className="h-8 w-full pl-8"
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setSelected([]);
                        }}
                    />
                </div>
                {!compact && controls}
                {canEdit && !archiveOpen && (
                    <div className="ml-auto flex">
                        <Button
                            size="sm"
                            className="rounded-r-none"
                            title="Upload files with the selected category and tags"
                            onClick={upload.openPicker}
                        >
                            <Upload />
                            <span className="max-[350px]:sr-only">Upload</span>
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    className="rounded-l-none border-l border-background/30 px-1"
                                    size="sm"
                                    aria-label="Upload options"
                                >
                                    <ChevronDown />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem
                                    onSelect={privateUpload.openPicker}
                                >
                                    <Lock />
                                    Upload privately · You and workspace owner
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                )}
                {upload.input}
                {privateUpload.input}
                {compact && (
                    <Dialog open={filtersOpen} onOpenChange={setFiltersOpen}>
                        <DialogContent className="flex max-h-[90dvh] flex-col gap-3 p-4">
                            <DialogHeader>
                                <DialogTitle>Filters and sort</DialogTitle>
                                <DialogDescription>
                                    Choose which files to show in this view.
                                </DialogDescription>
                            </DialogHeader>
                            <div className="min-h-0 space-y-3 overflow-y-auto">
                                <div className="flex flex-wrap gap-2">
                                    {controls}
                                </div>
                                {navigation}
                            </div>
                            <Button onClick={() => setFiltersOpen(false)}>
                                Show {visible.length}{' '}
                                {visible.length === 1 ? 'file' : 'files'}
                            </Button>
                        </DialogContent>
                    </Dialog>
                )}
            </div>

            <div className="flex min-h-0 flex-1 flex-col md:flex-row">
                {!compact && sidebar && navigation}
                <div className="flex min-h-0 min-w-0 flex-1 flex-col gap-3 overflow-y-auto p-4">
                    {target && (
                        <LabelEditor
                            target={target}
                            close={() => setTarget(null)}
                        />
                    )}
                    {canEdit &&
                        sharing &&
                        !sharing.archived_at &&
                        !sharing.restricted && (
                            <ExternalLinkDialog
                                key={'share-' + sharing.id}
                                file={sharing}
                                close={() => setLinkId(null)}
                            />
                        )}
                    {detail && (
                        <DocumentDetails
                            key={detail.id}
                            file={detail}
                            labels={labels}
                            close={() => selectFile(null)}
                            manageLink={() => setLinkId(detail.id)}
                            edit={() => setEditing([detail])}
                            openTask={(id, comment) => {
                                setDetailId(null);
                                onOpenTask(id, comment);
                            }}
                        />
                    )}
                    {editing.length > 0 &&
                        editing.every((e) =>
                            active.some((f) => f.id === e.id),
                        ) && (
                            <DocumentEditor
                                files={editing}
                                labels={labels}
                                close={() => {
                                    setEditing([]);
                                    setSelected([]);
                                }}
                            />
                        )}
                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                        {canEdit && editable.length > 0 && (
                            <Checkbox
                                aria-label="Select visible project documents"
                                checked={
                                    checked.length === editable.length
                                        ? true
                                        : checked.length
                                          ? 'indeterminate'
                                          : false
                                }
                                onCheckedChange={(all) =>
                                    setSelected(
                                        all
                                            ? editable.map(
                                                  (f) => f.document_id!,
                                              )
                                            : [],
                                    )
                                }
                            />
                        )}
                        {checked.length
                            ? checked.length + ' selected'
                            : visible.length +
                              ' of ' +
                              library.length +
                              (library.length === 1 ? ' file' : ' files')}
                        {checked.length > 0 && (
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={() => setEditing(checked)}
                            >
                                Edit selected
                            </Button>
                        )}
                        {labels
                            .filter(
                                (l) =>
                                    l.id === settings.category ||
                                    settings.tags.includes(l.id),
                            )
                            .map((l) => (
                                <button
                                    key={l.id}
                                    className="max-w-40 truncate rounded-full bg-muted px-2 py-1"
                                    onClick={() =>
                                        change(
                                            l.kind === 'tag'
                                                ? {
                                                      tags: settings.tags.filter(
                                                          (id) => id !== l.id,
                                                      ),
                                                  }
                                                : { category: null },
                                        )
                                    }
                                >
                                    {l.name} ×
                                </button>
                            ))}
                        {settings.category === 0 && (
                            <button onClick={() => change({ category: null })}>
                                Uncategorised ×
                            </button>
                        )}
                        <div
                            className="ml-auto flex shrink-0 rounded-md border bg-background p-0.5"
                            role="group"
                            aria-label="Document layout"
                        >
                            {(['list', 'grid'] as const).map((layout) => (
                                <Button
                                    key={layout}
                                    className="size-7 aria-pressed:text-foreground"
                                    variant={
                                        settings.layout === layout
                                            ? 'secondary'
                                            : 'ghost'
                                    }
                                    size="icon"
                                    aria-pressed={settings.layout === layout}
                                    aria-label={
                                        layout === 'list'
                                            ? 'List view'
                                            : 'Grid view'
                                    }
                                    title={
                                        layout === 'list'
                                            ? 'List view'
                                            : 'Grid view'
                                    }
                                    onClick={() =>
                                        setLocal({ ...settings, layout })
                                    }
                                >
                                    {layout === 'list' ? (
                                        <List />
                                    ) : (
                                        <LayoutGrid />
                                    )}
                                </Button>
                            ))}
                        </div>
                    </div>
                    <UploadProgressBar
                        progress={upload.progress ?? privateUpload.progress}
                    />

                    {archiveOpen && (
                        <div className="flex items-center justify-between gap-2 rounded-md bg-muted px-3 py-2 text-sm">
                            <span>Archived documents · Renewals paused</span>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setArchiveOpen(false);
                                    reset();
                                }}
                            >
                                All files
                            </Button>
                        </div>
                    )}
                    {archiveOpen && !archived.length ? (
                        <EmptyState
                            icon={Archive}
                            title="No archived documents"
                            description="Archived files will appear here."
                        />
                    ) : active.length === 0 && !archiveOpen ? (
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
                            <Button variant="outline" onClick={reset}>
                                Clear search and filters
                            </Button>
                        </EmptyState>
                    ) : (
                        <ul
                            className={
                                grid
                                    ? 'grid grid-cols-[repeat(auto-fill,minmax(min(100%,15rem),1fr))] gap-4'
                                    : 'divide-y rounded-lg border'
                            }
                        >
                            {visible.map((file) => (
                                <FileRow
                                    key={
                                        file.id +
                                        '-' +
                                        (file.version ??
                                            file.preview_url ??
                                            file.pdf_url)
                                    }
                                    file={file}
                                    grid={grid}
                                    manageLink={() => setLinkId(file.id)}
                                    labels={labels}
                                    today={today}
                                    open={() => selectFile(file)}
                                    edit={() => setEditing([file])}
                                    selected={checked.includes(file)}
                                    toggle={(id) =>
                                        setSelected((prev) =>
                                            prev.includes(id)
                                                ? prev.filter((n) => n !== id)
                                                : [...prev, id],
                                        )
                                    }
                                    onOpenTask={onOpenTask}
                                />
                            ))}
                        </ul>
                    )}
                </div>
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
    grid,
    manageLink,
    open,
    labels,
    today,
    edit,
    selected,
    toggle,
    file,
    onOpenTask,
}: {
    file: ProjectFile;
    grid: boolean;
    manageLink: () => void;
    labels: DocumentLabel[];
    today: string;
    open: () => void;
    edit: () => void;
    selected: boolean;
    toggle: (id: number) => void;
    onOpenTask: (taskId: number, commentId?: number) => void;
}) {
    const { project, canEdit, members } = useProject();
    const { task, document_id: documentId } = file;
    const category = labels.find((l) => l.id === file.category_id);
    const tags = labels.filter((l) => file.tag_ids?.includes(l.id));
    const days = file.expires_on ? daysLeft(file.expires_on, today) : null;
    // Screenshots have no filename of their own to download as.
    const download = file.source === 'screenshot' ? file.name : undefined;

    return (
        <li
            className={
                grid
                    ? cn(
                          'relative flex min-w-0 flex-col overflow-hidden rounded-xl border bg-background shadow-xs transition-colors hover:border-foreground/30',
                          selected && 'border-primary ring-1 ring-primary',
                      )
                    : 'flex items-start gap-1 px-2 py-3 hover:bg-muted/40 md:items-center md:gap-3 md:px-3 md:py-2'
            }
        >
            {canEdit && documentId !== null && !file.archived_at && (
                <Checkbox
                    className={
                        grid
                            ? 'absolute top-3 left-3 z-10 size-5 bg-background shadow-sm'
                            : 'mt-1 mr-1 md:m-0'
                    }
                    aria-label={'Select ' + file.name}
                    checked={selected}
                    onCheckedChange={() => toggle(documentId)}
                />
            )}
            {grid ? (
                <GridThumbnail file={file} open={open} />
            ) : (
                <div className="hidden sm:contents">
                    <FileThumbnail
                        name={file.original_name ?? file.name}
                        previewUrl={file.preview_url}
                    />
                </div>
            )}
            <div
                className={
                    grid ? 'min-w-0 flex-1 space-y-1.5 p-3' : 'min-w-0 flex-1'
                }
            >
                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        onClick={open}
                        title={file.name}
                        className={cn(
                            'line-clamp-2 text-left text-sm font-medium wrap-anywhere hover:underline',
                            !grid && 'xl:line-clamp-none xl:truncate',
                        )}
                    >
                        {file.name}
                    </button>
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
                {(documentId !== null || (canEdit && file.team_only)) && (
                    <div className="flex flex-wrap items-center gap-1.5 text-xs not-empty:mt-1">
                        {canEdit && file.external_link && (
                            <button
                                onClick={manageLink}
                                title="Manage external link"
                                className="flex items-center gap-1 rounded bg-amber-500/10 px-1.5 py-0.5 text-amber-700 hover:underline dark:text-amber-300"
                            >
                                <Link2 className="size-3" />
                                External link
                            </button>
                        )}
                        {file.version && file.version > 1 ? (
                            <span className="rounded bg-muted px-1.5 py-0.5">
                                v{file.version}
                            </span>
                        ) : null}
                        {file.restricted && (
                            <span className="flex items-center gap-1 rounded bg-violet-500/10 px-1.5 py-0.5 text-violet-700 dark:text-violet-300">
                                <Lock className="size-3" />
                                Restricted
                            </span>
                        )}
                        {canEdit &&
                            file.team_only &&
                            !file.external_link &&
                            !file.restricted && (
                                <span className="flex shrink-0 items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-xs text-muted-foreground">
                                    <Lock className="size-3" /> Team only
                                </span>
                            )}
                        {canEdit && !file.team_only && documentId !== null && (
                            <span className="flex items-center gap-1 rounded bg-blue-500/10 px-1.5 py-0.5 text-blue-700 dark:text-blue-300">
                                <LockOpen className="size-3" />
                                Shared with clients
                            </span>
                        )}
                        {category && (
                            <span className="flex min-w-0 items-center gap-1">
                                <CategoryIcon label={category} />
                                <span className="truncate">
                                    {category.name}
                                </span>
                            </span>
                        )}
                        <TagList tags={tags} className="flex-wrap" />
                        {days !== null && file.expires_on && (
                            <span
                                className={cn(
                                    'rounded px-1.5 py-0.5',
                                    days < 0
                                        ? 'bg-red-500/10 text-red-700 dark:text-red-300'
                                        : days <= 30
                                          ? 'bg-amber-500/10 text-amber-700 dark:text-amber-300'
                                          : 'bg-muted',
                                )}
                            >
                                {days < 0
                                    ? 'Expired '
                                    : days === 0
                                      ? 'Expires today · '
                                      : days <= 30
                                        ? 'Expiring soon · '
                                        : 'Expires '}
                                <time dateTime={file.expires_on}>
                                    {new Date(
                                        file.expires_on,
                                    ).toLocaleDateString('en-GB', {
                                        day: 'numeric',
                                        month: 'short',
                                        year: 'numeric',
                                        timeZone: 'UTC',
                                    })}
                                </time>
                            </span>
                        )}
                        {file.remind_user_id && (
                            <span className="flex items-center gap-1 text-muted-foreground">
                                <Bell className="size-3" />
                                {file.renewal_mode === 'task'
                                    ? 'Task'
                                    : file.renewal_mode === 'both'
                                      ? 'Email + task'
                                      : file.reminded_at
                                        ? 'Sent'
                                        : file.remind_days +
                                          (file.remind_days === 1
                                              ? ' day'
                                              : ' days') +
                                          ' before'}{' '}
                                ·{' '}
                                {members.find(
                                    (m) => m.id === file.remind_user_id,
                                )?.name ?? 'Unavailable recipient'}
                            </span>
                        )}
                    </div>
                )}
            </div>
            <div
                className={
                    grid
                        ? 'flex items-center justify-end gap-1 border-t px-2 py-1'
                        : 'contents'
                }
            >
                {grid && (
                    <button
                        onClick={open}
                        className="mr-auto px-1 text-xs font-medium text-muted-foreground hover:text-foreground"
                    >
                        View details
                    </button>
                )}
                {grid &&
                    canEdit &&
                    documentId !== null &&
                    !file.restricted &&
                    !file.archived_at &&
                    !project.archived_at && (
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            aria-label={'External link for ' + file.name}
                            title="External link"
                            onClick={manageLink}
                        >
                            <Link2 />
                        </Button>
                    )}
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
                            <DropdownMenuItem onSelect={open}>
                                <Files />
                                View details
                            </DropdownMenuItem>
                            {!file.archived_at && (
                                <>
                                    {!file.restricted &&
                                        !project.archived_at && (
                                            <DropdownMenuItem
                                                onSelect={manageLink}
                                            >
                                                <Link2 />
                                                {file.external_link
                                                    ? 'Manage external link'
                                                    : 'Create external link'}
                                            </DropdownMenuItem>
                                        )}
                                    <DropdownMenuItem onSelect={edit}>
                                        <Pencil /> Edit document
                                    </DropdownMenuItem>
                                    {!file.restricted && (
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                shareDocument(
                                                    project.id,
                                                    documentId,
                                                    file.team_only,
                                                )
                                            }
                                        >
                                            {file.team_only ? (
                                                <LockOpen />
                                            ) : (
                                                <Lock />
                                            )}
                                            {file.team_only
                                                ? 'Share with clients'
                                                : file.external_link
                                                  ? 'Stop sharing with clients'
                                                  : 'Make team only'}
                                        </DropdownMenuItem>
                                    )}
                                </>
                            )}
                            <DropdownMenuItem
                                onSelect={() =>
                                    archiveDocument(project.id, file)
                                }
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
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={() =>
                                    confirm(
                                        `Move ${file.name} and all versions to Trash for 30 days? Client sharing and external links will stop.`,
                                    ) && deleteDocument(project.id, documentId)
                                }
                            >
                                <Trash2 /> Move to Trash
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>{' '}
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
