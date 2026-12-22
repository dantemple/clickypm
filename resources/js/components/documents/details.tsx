import {
    Link2,
    Download,
    FileText,
    Pencil,
    Lock,
    LockOpen,
    ArrowUpRight,
    CalendarClock,
    CheckCircle2,
} from 'lucide-react';
import { lazy, Suspense } from 'react';
import { useProject } from '@/components/projects/project-context';
import { TagList } from '@/components/tasks/tag-badge';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetDescription,
} from '@/components/ui/sheet';
import { formatDateTime, formatFileSize, taskKey } from '@/lib/tasks';
import type { DocumentLabel, ProjectFile } from '@/types';
import { Lifecycle } from './lifecycle';
import { CategoryIcon } from './editor';

const PdfPreview = lazy(() =>
    import('./pdf-preview').catch(() => ({
        default: () => (
            <p className="p-4 text-sm">
                PDF preview unavailable. Download the file to read it.
            </p>
        ),
    })),
);

function date(value: string) {
    return new Date(value).toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
}

export function DocumentDetails({
    file,
    labels,
    close,
    manageLink,
    edit,
    openTask,
}: {
    file: ProjectFile;
    labels: DocumentLabel[];
    close: () => void;
    manageLink: () => void;
    edit: () => void;
    openTask: (id: number, commentId?: number) => void;
}) {
    const { project, canEdit, members } = useProject();
    const category = labels.find((l) => l.id === file.category_id);
    const tags = labels.filter((l) => file.tag_ids?.includes(l.id));
    const recipient = members.find(
        (m) => m.id === file.remind_user_id && !m.isClient,
    );
    const scheduled =
        file.remind_days && file.expires_on
            ? new Date(
                  Date.parse(file.expires_on) - file.remind_days * 86400000,
              ).toISOString()
            : null;
    const today = new Date().toISOString().slice(0, 10);
    const timing =
        scheduled && scheduled.slice(0, 10) <= today
            ? 'at the next daily check'
            : 'on ' + (scheduled ? date(scheduled) : '');
    const current = file.renewals?.find(
        (t) => t.expires_on === file.expires_on,
    );
    const editable = canEdit && file.document_id !== null;
    const expired = file.expires_on && file.expires_on < today;
    return (
        <Sheet open onOpenChange={close}>
            <SheetContent className="w-full gap-0 sm:max-w-xl">
                <SheetHeader className="gap-2 border-b p-5 pr-12">
                    <SheetTitle className="wrap-anywhere">
                        {file.name}
                    </SheetTitle>
                    <SheetDescription className="wrap-anywhere">
                        {file.original_name &&
                            file.original_name !== file.name &&
                            file.original_name + ' · '}
                        {file.user?.name ?? 'Unknown uploader'} ·{' '}
                        {formatDateTime(file.created_at)}
                        {file.size !== null &&
                            ' · ' + formatFileSize(file.size)}
                    </SheetDescription>
                </SheetHeader>
                <div className="min-h-0 flex-1 space-y-5 overflow-y-auto p-5 text-sm">
                    <div className="overflow-hidden rounded-lg border bg-muted/50">
                        {file.pdf_url ? (
                            <Suspense
                                fallback={<p className="p-4">Loading PDF…</p>}
                            >
                                <PdfPreview
                                    key={file.pdf_url}
                                    url={file.pdf_url}
                                />
                            </Suspense>
                        ) : file.preview_url ? (
                            <a
                                href={file.preview_url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <img
                                    src={file.preview_url}
                                    alt={file.name}
                                    className="mx-auto max-h-[52dvh] object-contain"
                                />
                            </a>
                        ) : (
                            <div className="flex flex-col items-center gap-2 p-6 text-muted-foreground">
                                <FileText />
                                Download this file to view it.
                            </div>
                        )}
                    </div>
                    {editable &&
                        !file.restricted &&
                        !file.archived_at &&
                        !project.archived_at && (
                            <Button
                                variant="outline"
                                className="w-full"
                                onClick={manageLink}
                            >
                                <Link2 />
                                {file.external_link
                                    ? 'Manage external link'
                                    : 'Create external link'}
                            </Button>
                        )}
                    {file.document_id !== null && (
                        <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-5 gap-y-3 [&_dt]:text-muted-foreground">
                            <dt>Visibility</dt>
                            <dd className="flex items-center gap-1.5">
                                {file.restricted ? (
                                    <>
                                        <Lock className="size-4" /> Restricted
                                    </>
                                ) : file.external_link && file.team_only ? (
                                    <>
                                        <Link2 className="size-4" />
                                        Team and link holders
                                    </>
                                ) : file.team_only ? (
                                    <>
                                        <Lock className="size-4" />
                                        Team only
                                    </>
                                ) : (
                                    <>
                                        <LockOpen className="size-4" />
                                        Shared with clients
                                    </>
                                )}
                            </dd>
                            <dt>Category</dt>
                            <dd className="flex items-center gap-1.5 wrap-anywhere">
                                {category ? (
                                    <>
                                        <CategoryIcon label={category} />
                                        {category.name}
                                    </>
                                ) : (
                                    'Uncategorised'
                                )}
                            </dd>
                            <dt>Tags</dt>
                            <dd>
                                {tags.length ? (
                                    <TagList
                                        tags={tags}
                                        max={tags.length}
                                        className="flex-wrap"
                                    />
                                ) : (
                                    'None'
                                )}
                            </dd>
                            <dt>Expiry</dt>
                            <dd>
                                {file.expires_on
                                    ? date(file.expires_on) +
                                      (expired ? ' · Expired' : '')
                                    : 'No expiry'}
                            </dd>
                        </dl>
                    )}
                    {editable && <Lifecycle file={file} close={close} />}
                    {editable && (
                        <section className="space-y-2 border-t pt-4">
                            <h3 className="flex items-center gap-2 font-medium">
                                <CalendarClock className="size-4" />
                                Renewals
                            </h3>
                            {file.archived_at ? (
                                <p className="text-muted-foreground">
                                    Archived · Renewals paused
                                </p>
                            ) : scheduled && !recipient ? (
                                <p className="text-muted-foreground">
                                    Renewals paused. Choose a current team
                                    member.
                                </p>
                            ) : scheduled && file.remind_days ? (
                                <div className="space-y-1 text-muted-foreground">
                                    <p>
                                        {recipient?.name ??
                                            'Choose a current team member'}{' '}
                                        · {file.remind_days}{' '}
                                        {file.remind_days === 1
                                            ? 'day'
                                            : 'days'}{' '}
                                        before expiry
                                    </p>
                                    {file.renewal_mode !== 'task' && (
                                        <p>
                                            {file.reminded_at
                                                ? 'Email sent ' +
                                                  formatDateTime(
                                                      file.reminded_at,
                                                  )
                                                : expired
                                                  ? 'Email skipped'
                                                  : 'Email due ' + timing}
                                        </p>
                                    )}
                                    {file.renewal_mode !== 'email' &&
                                        !current && (
                                            <p>
                                                {file.task_generated
                                                    ? 'The renewal task was moved or deleted.'
                                                    : expired
                                                      ? 'Task window closed'
                                                      : 'Create task ' + timing}
                                            </p>
                                        )}
                                </div>
                            ) : (
                                <p className="text-muted-foreground">
                                    No renewal email or task scheduled.
                                </p>
                            )}
                            {file.renewals?.map((t) => (
                                <button
                                    key={t.id}
                                    className="flex w-full items-center gap-2 rounded-md border p-3 text-left hover:bg-muted"
                                    onClick={() => openTask(t.id)}
                                >
                                    {t.done && (
                                        <CheckCircle2
                                            className="size-4 shrink-0 text-green-600"
                                            aria-label="Completed"
                                        />
                                    )}
                                    <span className="min-w-0 flex-1 wrap-anywhere">
                                        {t.title}
                                        <span className="block text-xs text-muted-foreground">
                                            {taskKey(project.key, t)} ·{' '}
                                            {date(t.expires_on)}
                                        </span>
                                    </span>
                                    <ArrowUpRight className="size-4" />
                                </button>
                            ))}
                        </section>
                    )}
                    {editable && file.notes && (
                        <section className="space-y-2 border-t pt-4">
                            <h3 className="font-medium">Internal notes</h3>
                            <p className="wrap-anywhere whitespace-pre-wrap text-muted-foreground">
                                {file.notes}
                            </p>
                        </section>
                    )}
                    {file.task && (
                        <Button
                            variant="outline"
                            className="max-w-full"
                            onClick={() =>
                                openTask(
                                    file.task!.id,
                                    file.comment_id ?? undefined,
                                )
                            }
                        >
                            <span className="truncate">
                                {taskKey(project.key, file.task)} ·{' '}
                                {file.task.title}
                            </span>
                            <ArrowUpRight />
                        </Button>
                    )}
                </div>
                <div className="flex flex-wrap justify-end gap-2 border-t p-4">
                    <Button asChild variant="outline">
                        <a
                            href={file.download_url}
                            download={
                                file.source === 'screenshot'
                                    ? file.name
                                    : undefined
                            }
                        >
                            <Download />
                            Download
                        </a>
                    </Button>
                    {editable && !file.archived_at && (
                        <Button onClick={edit}>
                            <Pencil />
                            Edit details
                        </Button>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
