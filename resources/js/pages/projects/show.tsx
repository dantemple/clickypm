import { Head, router } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Columns3,
    Copy,
    Eye,
    EyeOff,
    FolderInput,
    GitBranch,
    Layers,
    ListChecks,
    ListPlus,
    MoreHorizontal,
    Plus,
    Printer,
    Search,
    SearchX,
    Settings,
    SlidersHorizontal,
    Tags,
} from 'lucide-react';
import {
    Suspense,
    lazy,
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';
import { usePersonalFilters } from '@/hooks/use-personal-filters';
import { toast } from 'sonner';
import { Confetti } from '@/components/confetti';
import { EmptyState } from '@/components/empty-state';
import { GanttSkeleton } from '@/components/gantt/gantt-skeleton';
import { ProjectContext } from '@/components/projects/project-context';
import {
    MoveProjectDialog,
    useMoveDestinations,
} from '@/components/projects/move-project-dialog';
import { ProjectFieldsDialog } from '@/components/projects/project-fields-dialog';
import { ProjectSettingsDialog } from '@/components/projects/project-settings-dialog';
import { StatusesDialog } from '@/components/projects/statuses-dialog';
import { TagsDialog } from '@/components/projects/tags-dialog';
import { ViewTabs } from '@/components/projects/view-tabs';
import { DocumentsView } from '@/components/views/documents-view';
import { BulkActionBar } from '@/components/tasks/bulk-action-bar';
import { TaskSelectionProvider } from '@/components/tasks/task-selection';
import { RequestsInbox } from '@/components/tasks/requests-inbox';
import { GitHubDialog } from '@/components/projects/github-dialog';
import { TaskSheet } from '@/components/tasks/task-sheet';
import { Button } from '@/components/ui/button';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { DuplicateDialog } from '@/components/projects/duplicate-dialog';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { BoardView } from '@/components/views/board-view';
import { FilterMenu } from '@/components/views/filter-menu';
import { ListView } from '@/components/views/list-view';
import {
    TableView,
    columnLabel,
    tableColumns,
} from '@/components/views/table-view';
import { cleanFilters, countFilters, matchesFilters } from '@/lib/filters';
import { matchesSearch } from '@/lib/tasks';
import { useProjectLiveUpdates } from '@/lib/live-updates';
import { saveViewSettings } from '@/lib/views';
import {
    archive as archiveProject,
    show as showProject,
    unarchive as unarchiveProject,
} from '@/routes/projects';
import { show as showView } from '@/routes/projects/views';
import type {
    Activity,
    Attachment,
    Comment,
    CustomField,
    GanttZoom,
    GitHubLink,
    GroupBy,
    Member,
    PriorityOption,
    Project,
    ProjectFile,
    DocumentLabel,
    ProjectGitHubSettings,
    ProjectView,
    Status,
    Subtask,
    Tag,
    Task,
    TaskDependency,
    TaskApproval,
    SourceComment,
    ViewSettings,
} from '@/types';

type Props = {
    project: Project;
    canEdit: boolean;
    views: ProjectView[];
    view: ProjectView;
    statuses: Status[];
    tags: Tag[];
    customFields: CustomField[];
    workspaceFields: CustomField[];
    canManageFields: boolean;
    tasks: Task[];
    requests: Task[];
    dependencies: TaskDependency[];
    /** The GitHub module's settings; null when it's off or you can't edit. */
    github: ProjectGitHubSettings | null;
    githubLinks: GitHubLink[];
    openTaskId: number | null;
    comments: Comment[];
    approval: TaskApproval | null;
    sourceComment: SourceComment | null;
    renewalDocument: { name: string; url: string } | null;
    subtasks: Subtask[];
    attachments: Attachment[];
    /** Every file in the project; only sent for the Documents view. */
    documents: ProjectFile[];
    documentLabels: DocumentLabel[];
    activity: Activity[];
    members: Member[];
    priorities: PriorityOption[];
    maxUploadMegabytes: number;
};

function LoadingView() {
    return (
        <div className="h-[calc(100vh-15rem)] min-h-96 p-4">
            <GanttSkeleton />
        </div>
    );
}

// The chart library is only loaded once someone opens a Gantt view.
const GanttView = lazy(() =>
    import('@/components/views/gantt-view').then((module) => ({
        default: module.GanttView,
    })),
);

const GROUP_LABELS: Record<GroupBy, string> = {
    none: 'None',
    status: 'Status',
    priority: 'Priority',
    assignee: 'Assignee',
};

export default function ProjectShow({
    project,
    canEdit,
    views,
    view,
    statuses,
    tags,
    customFields,
    workspaceFields,
    canManageFields,
    tasks,
    requests,
    openTaskId,
    approval,
    sourceComment,
    renewalDocument,
    comments,
    subtasks,
    attachments,
    documents,
    documentLabels,
    activity,
    dependencies,
    members,
    priorities,
    maxUploadMegabytes,
    github,
    githubLinks,
}: Props) {
    const [search, setSearch] = useState('');
    const [selectedTaskId, setSelectedTaskId] = useState(openTaskId);

    useProjectLiveUpdates(project.id, selectedTaskId);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [statusesOpen, setStatusesOpen] = useState(false);
    const [tagsOpen, setTagsOpen] = useState(false);
    const [fieldsOpen, setFieldsOpen] = useState(false);
    const [githubOpen, setGithubOpen] = useState(false);
    const [duplicating, setDuplicating] = useState(false);
    const [moveOpen, setMoveOpen] = useState(false);
    const canMove = project.canDelete && useMoveDestinations().length > 0;
    const [newTaskOpen, setNewTaskOpen] = useState(false);
    // The Gantt chart is client-only: server rendering can't wait for a
    // lazy chunk, so it gets the spinner until the page has mounted.
    const [mounted, setMounted] = useState(false);
    useEffect(() => setMounted(true), []);

    // Filters are personal until explicitly saved. Clients keep all changes local.
    const [localSettings, setLocalSettings] = useState<{
        viewId: number;
        settings: Partial<ViewSettings>;
    } | null>(null);
    const [personal, savePersonal] = usePersonalFilters<
        Pick<ViewSettings, 'filters' | 'show_closed'>
    >('view.' + view.id);
    const settings: ViewSettings = {
        ...view.settings,
        ...(canEdit ? personal : {}),
        ...(localSettings?.viewId === view.id ? localSettings.settings : {}),
    };
    const groupBy =
        settings.group_by ?? (view.type === 'table' ? 'none' : 'status');
    const changeSettings = (changes: Partial<ViewSettings>) => {
        if (canEdit && !('filters' in changes || 'show_closed' in changes)) {
            saveViewSettings(project.id, view, changes);

            return;
        }

        setLocalSettings({
            viewId: view.id,
            settings: {
                ...(localSettings?.viewId === view.id
                    ? localSettings.settings
                    : {}),
                ...changes,
            },
        });
    };

    const archive = () => {
        if (
            confirm(
                `Archive “${project.name}”? It leaves the sidebar, dashboard, timeline and search until it's unarchived. Nothing is deleted.`,
            )
        ) {
            router.post(archiveProject.url({ project: project.id }));
        }
    };

    const unarchive = () =>
        router.post(
            unarchiveProject.url({ project: project.id }),
            {},
            {
                preserveScroll: true,
            },
        );

    const doneStatusIds = new Set(
        statuses.filter((status) => status.is_done).map((status) => status.id),
    );
    const filters = cleanFilters(settings.filters, members, tags);
    const filterCount = countFilters(filters);
    const filtersChanged =
        !!settings.show_closed !== !!view.settings.show_closed ||
        JSON.stringify(filters) !==
            JSON.stringify(cleanFilters(view.settings.filters, members, tags));

    const saveFilters = () => {
        saveViewSettings(
            project.id,
            view,
            { filters, show_closed: settings.show_closed },
            () => {
                setLocalSettings((current) =>
                    current === localSettings ? null : current,
                );
                if (personal) savePersonal(null);
                toast.success('Filters saved for everyone using this view');
            },
        );
    };
    const visibleTasks = tasks.filter(
        (task) =>
            (settings.show_closed || !doneStatusIds.has(task.status_id)) &&
            matchesFilters(task, filters) &&
            matchesSearch(task, search, project.key),
    );
    const openTask =
        [...tasks, ...requests].find((task) => task.id === selectedTaskId) ??
        null;
    const closedCount = tasks.filter((task) =>
        doneStatusIds.has(task.status_id),
    ).length;
    const openCount = tasks.length - closedCount;

    // Closing the project's last open task earns a small celebration,
    // whoever on the team closed it.
    const [celebrating, setCelebrating] = useState(false);
    const stopCelebrating = useCallback(() => setCelebrating(false), []);
    const previous = useRef({ openCount, closedCount });
    useEffect(() => {
        const before = previous.current;
        previous.current = { openCount, closedCount };

        if (
            before.openCount > 0 &&
            openCount === 0 &&
            closedCount > before.closedCount
        ) {
            setCelebrating(true);
            toast.success('Every task in this project is done', {
                description: project.name,
            });
        }
    }, [openCount, closedCount, project.name]);

    // The views' own "add task" rows are enough once a project has tasks;
    // before that, or when a search or filter finds nothing, say so plainly.
    const searching = search.trim() !== '';
    const visibleRequests = requests.filter((request) =>
        matchesSearch(request, search, project.key),
    );
    const noTasksYet =
        !searching &&
        tasks.length === 0 &&
        requests.length === 0 &&
        view.type !== 'gantt';
    const nothingFound =
        visibleTasks.length === 0 &&
        (searching
            ? visibleRequests.length === 0
            : tasks.length > 0 && filterCount > 0 && view.type !== 'gantt');
    const showViewContent =
        !noTasksYet &&
        !nothingFound &&
        !(searching && visibleTasks.length === 0) &&
        (tasks.length > 0 || view.type === 'gantt');

    // The open task lives in the URL (?task=) so it can be linked to, and so
    // the server sends that task's comments along with every page refresh.
    // Adding ?comment= points out one of its comments.
    const selectTask = (taskId: number | null, commentId?: number) => {
        setSelectedTaskId(taskId);
        router.get(
            showView.url(
                { project: project.id, view: view.id },
                taskId
                    ? { query: { task: taskId, comment: commentId } }
                    : undefined,
            ),
            {},
            {
                only: [
                    'openTaskId',
                    'comments',
                    'subtasks',
                    'attachments',
                    'activity',
                    'githubLinks',
                    'approval',
                    'sourceComment',
                    'renewalDocument',
                ],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    return (
        <ProjectContext.Provider
            value={{
                project,
                statuses,
                members,
                priorities,
                customFields,
                tags,
                canEdit,
                openTask: (task) => selectTask(task.id),
            }}
        >
            <Head title={`${project.name} · ${view.name}`} />

            <div className="flex min-h-0 flex-1 flex-col">
                <header className="flex items-center gap-3 px-4 pt-4 pb-2">
                    <span
                        className="size-6 shrink-0 rounded-md"
                        style={{ backgroundColor: project.color }}
                    />
                    <div className="min-w-0">
                        <h1 className="flex items-center gap-2 truncate text-xl font-semibold">
                            {project.name}
                            {canEdit && project.hidden_from_clients && (
                                <span className="flex items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-xs font-medium text-muted-foreground">
                                    <EyeOff className="size-3" /> Internal
                                </span>
                            )}
                        </h1>
                        {project.description && (
                            <p className="truncate text-sm text-muted-foreground">
                                {project.description}
                            </p>
                        )}
                    </div>
                    {canEdit && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    aria-label="Project options"
                                >
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                <DropdownMenuItem
                                    onSelect={() => setSettingsOpen(true)}
                                >
                                    <Settings /> Project settings
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => setDuplicating(true)}
                                >
                                    <Copy /> Duplicate project
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => setStatusesOpen(true)}
                                >
                                    <ListChecks /> Edit statuses
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => setTagsOpen(true)}
                                >
                                    <Tags /> Edit tags
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => setFieldsOpen(true)}
                                >
                                    <SlidersHorizontal /> Custom fields
                                </DropdownMenuItem>
                                {github && (
                                    <DropdownMenuItem
                                        onSelect={() => setGithubOpen(true)}
                                    >
                                        <GitBranch /> GitHub
                                    </DropdownMenuItem>
                                )}
                                <DropdownMenuSeparator />
                                {project.archived_at ? (
                                    <DropdownMenuItem onSelect={unarchive}>
                                        <ArchiveRestore /> Unarchive project
                                    </DropdownMenuItem>
                                ) : (
                                    <DropdownMenuItem onSelect={archive}>
                                        <Archive /> Archive project
                                    </DropdownMenuItem>
                                )}
                                {canMove && (
                                    <DropdownMenuItem
                                        onSelect={() => setMoveOpen(true)}
                                    >
                                        <FolderInput /> Move to workspace
                                    </DropdownMenuItem>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </header>

                {project.archived_at && (
                    <div className="flex flex-wrap items-center gap-3 border-b bg-muted/40 px-4 py-2 text-sm">
                        <Archive className="size-4 text-muted-foreground" />
                        <span className="flex-1">
                            This project is archived. It stays readable but is
                            out of the sidebar, dashboard, timeline and search.
                        </span>
                        {canEdit && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={unarchive}
                            >
                                <ArchiveRestore /> Unarchive
                            </Button>
                        )}
                    </div>
                )}

                <ViewTabs
                    project={project}
                    views={views}
                    current={view}
                    canEdit={canEdit}
                />

                {view.type === 'documents' ? (
                    <DocumentsView
                        key={view.id}
                        files={documents}
                        labels={documentLabels}
                        view={view}
                        maxUploadMegabytes={maxUploadMegabytes}
                        onOpenTask={selectTask}
                    />
                ) : (
                    <>
                        <div className="flex flex-wrap items-center gap-2 border-b px-4 py-2">
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="search"
                                    value={search}
                                    placeholder="Search tasks and requests"
                                    className="h-8 w-48 pl-8 sm:w-60"
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                />
                            </div>

                            {(view.type === 'list' ||
                                view.type === 'table') && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline" size="sm">
                                            <Layers /> Group:{' '}
                                            {GROUP_LABELS[groupBy]}
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start">
                                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                                            Group by
                                        </DropdownMenuLabel>
                                        <DropdownMenuRadioGroup
                                            value={groupBy}
                                            onValueChange={(value) =>
                                                changeSettings({
                                                    group_by: value as GroupBy,
                                                })
                                            }
                                        >
                                            {(
                                                Object.keys(
                                                    GROUP_LABELS,
                                                ) as GroupBy[]
                                            )
                                                // A list is always grouped.
                                                .filter(
                                                    (key) =>
                                                        key !== 'none' ||
                                                        view.type === 'table',
                                                )
                                                .map((key) => (
                                                    <DropdownMenuRadioItem
                                                        key={key}
                                                        value={key}
                                                    >
                                                        {GROUP_LABELS[key]}
                                                    </DropdownMenuRadioItem>
                                                ))}
                                        </DropdownMenuRadioGroup>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}

                            {view.type === 'table' && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline" size="sm">
                                            <Columns3 /> Columns
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start">
                                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                                            Show columns
                                        </DropdownMenuLabel>
                                        {tableColumns(customFields).map(
                                            (column) => {
                                                // Drop columns for fields the project
                                                // no longer uses, so the save validates.
                                                const columns = (
                                                    settings.columns ?? []
                                                ).filter((c) =>
                                                    tableColumns(
                                                        customFields,
                                                    ).includes(c),
                                                );

                                                return (
                                                    <DropdownMenuCheckboxItem
                                                        key={column}
                                                        checked={columns.includes(
                                                            column,
                                                        )}
                                                        onSelect={(event) =>
                                                            event.preventDefault()
                                                        }
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            changeSettings({
                                                                columns: checked
                                                                    ? [
                                                                          ...columns,
                                                                          column,
                                                                      ]
                                                                    : columns.filter(
                                                                          (c) =>
                                                                              c !==
                                                                              column,
                                                                      ),
                                                            })
                                                        }
                                                    >
                                                        {columnLabel(
                                                            column,
                                                            customFields,
                                                        )}
                                                    </DropdownMenuCheckboxItem>
                                                );
                                            },
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}

                            {view.type === 'gantt' && (
                                <ToggleGroup
                                    type="single"
                                    size="sm"
                                    variant="outline"
                                    value={settings.zoom ?? 'week'}
                                    onValueChange={(value) =>
                                        value &&
                                        changeSettings({
                                            zoom: value as GanttZoom,
                                        })
                                    }
                                    aria-label="Zoom"
                                >
                                    <ToggleGroupItem value="day">
                                        Day
                                    </ToggleGroupItem>
                                    <ToggleGroupItem value="week">
                                        Week
                                    </ToggleGroupItem>
                                    <ToggleGroupItem value="month">
                                        Month
                                    </ToggleGroupItem>
                                </ToggleGroup>
                            )}

                            {view.type === 'gantt' && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => window.print()}
                                >
                                    <Printer /> Print
                                </Button>
                            )}

                            <FilterMenu
                                filters={filters}
                                onChange={(next) =>
                                    changeSettings({ filters: next })
                                }
                            />

                            <Button
                                variant={
                                    settings.show_closed
                                        ? 'secondary'
                                        : 'outline'
                                }
                                size="sm"
                                onClick={() =>
                                    changeSettings({
                                        show_closed: !settings.show_closed,
                                    })
                                }
                            >
                                {settings.show_closed ? <Eye /> : <EyeOff />}
                                {settings.show_closed
                                    ? 'Showing closed'
                                    : `Closed hidden (${closedCount})`}
                            </Button>

                            {canEdit && (personal || filtersChanged) && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button size="sm" variant="outline">
                                            {personal
                                                ? 'My filters'
                                                : 'Save filters'}
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                savePersonal({
                                                    filters,
                                                    show_closed:
                                                        !!settings.show_closed,
                                                })
                                            }
                                        >
                                            Save for me on this browser
                                        </DropdownMenuItem>
                                        {filtersChanged && (
                                            <DropdownMenuItem
                                                onSelect={saveFilters}
                                            >
                                                Save for everyone
                                            </DropdownMenuItem>
                                        )}
                                        {personal && (
                                            <DropdownMenuItem
                                                onSelect={() => {
                                                    if (savePersonal(null))
                                                        setLocalSettings(null);
                                                }}
                                            >
                                                Use shared filters
                                            </DropdownMenuItem>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                            {canEdit &&
                                (personal || filtersChanged) &&
                                localSettings?.viewId === view.id && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => setLocalSettings(null)}
                                    >
                                        Reset filters
                                    </Button>
                                )}

                            <Button
                                size="sm"
                                className="ml-auto"
                                onClick={() => setNewTaskOpen(true)}
                            >
                                <Plus /> {canEdit ? 'Task' : 'Request a task'}
                            </Button>
                        </div>

                        <TaskSelectionProvider
                            key={view.id}
                            tasks={visibleTasks}
                        >
                            <div className="min-h-0 flex-1 overflow-y-auto">
                                <RequestsInbox
                                    requests={visibleRequests}
                                    searching={searching}
                                />
                                {noTasksYet && (
                                    <EmptyState
                                        icon={ListPlus}
                                        className="m-4"
                                        title="No tasks yet"
                                        description={
                                            canEdit
                                                ? 'Break the work down into tasks, then assign them and set due dates.'
                                                : 'Ask the team for something and it will appear here once they accept it.'
                                        }
                                    >
                                        <Button
                                            onClick={() => setNewTaskOpen(true)}
                                        >
                                            <Plus />{' '}
                                            {canEdit
                                                ? 'Create your first task'
                                                : 'Request a task'}
                                        </Button>
                                    </EmptyState>
                                )}
                                {nothingFound && (
                                    <EmptyState
                                        icon={SearchX}
                                        className="m-4"
                                        title={
                                            searching
                                                ? `No tasks or requests match “${search.trim()}”`
                                                : 'No tasks match these filters'
                                        }
                                        description={
                                            !settings.show_closed
                                                ? 'Closed tasks are hidden, so it may be among those.'
                                                : searching && filterCount > 0
                                                  ? 'The filters on this view are narrowing the search too.'
                                                  : searching
                                                    ? 'Try a different word or a task key.'
                                                    : 'Loosen or clear the filters to see more.'
                                        }
                                    >
                                        <div className="flex flex-wrap justify-center gap-2">
                                            {searching && (
                                                <Button
                                                    variant="outline"
                                                    onClick={() =>
                                                        setSearch('')
                                                    }
                                                >
                                                    Clear search
                                                </Button>
                                            )}
                                            {filterCount > 0 && (
                                                <Button
                                                    variant="outline"
                                                    onClick={() =>
                                                        changeSettings({
                                                            filters: {},
                                                        })
                                                    }
                                                >
                                                    Clear filters
                                                </Button>
                                            )}
                                        </div>
                                    </EmptyState>
                                )}
                                {view.type === 'list' && showViewContent && (
                                    <ListView
                                        tasks={visibleTasks}
                                        settings={settings}
                                    />
                                )}
                                {view.type === 'table' && showViewContent && (
                                    <TableView
                                        tasks={visibleTasks}
                                        settings={settings}
                                        onSettingsChange={changeSettings}
                                    />
                                )}
                                {view.type === 'board' && showViewContent && (
                                    <BoardView
                                        tasks={visibleTasks}
                                        settings={settings}
                                    />
                                )}
                                {view.type === 'gantt' &&
                                    showViewContent &&
                                    (mounted ? (
                                        <Suspense fallback={<LoadingView />}>
                                            <GanttView
                                                tasks={visibleTasks}
                                                dependencies={dependencies}
                                                settings={settings}
                                            />
                                        </Suspense>
                                    ) : (
                                        <LoadingView />
                                    ))}
                            </div>
                            {/* Outside the scroll container, so it can stick to the window. */}
                            <BulkActionBar />
                        </TaskSelectionProvider>
                    </>
                )}
            </div>

            <TaskSheet
                task={openTask}
                tasks={[...tasks, ...requests]}
                dependencies={dependencies}
                loading={openTaskId !== selectedTaskId}
                details={
                    openTaskId === selectedTaskId
                        ? {
                              comments,
                              subtasks,
                              attachments,
                              activity,
                              githubLinks,
                              approval,
                              sourceComment,
                              renewalDocument,
                          }
                        : {
                              comments: [],
                              subtasks: [],
                              attachments: [],
                              activity: [],
                              githubLinks: [],
                          }
                }
                onClose={() => selectTask(null)}
            />

            {celebrating && <Confetti onDone={stopCelebrating} />}

            <NewTaskDialog
                projectId={project.id}
                isRequest={!canEdit}
                maxUploadMegabytes={maxUploadMegabytes}
                open={newTaskOpen}
                onOpenChange={setNewTaskOpen}
            />

            {canEdit && (
                <>
                    {duplicating && (
                        <DuplicateDialog
                            project={project}
                            onClose={() => setDuplicating(false)}
                        />
                    )}
                    <ProjectSettingsDialog
                        project={project}
                        open={settingsOpen}
                        onOpenChange={setSettingsOpen}
                    />

                    <MoveProjectDialog
                        project={project}
                        open={moveOpen}
                        onOpenChange={setMoveOpen}
                    />

                    <StatusesDialog
                        project={project}
                        statuses={statuses}
                        open={statusesOpen}
                        onOpenChange={setStatusesOpen}
                    />

                    <TagsDialog
                        project={project}
                        tags={tags}
                        open={tagsOpen}
                        onOpenChange={setTagsOpen}
                    />

                    <ProjectFieldsDialog
                        project={project}
                        enabled={customFields}
                        workspaceFields={workspaceFields}
                        canManageFields={canManageFields}
                        open={fieldsOpen}
                        onOpenChange={setFieldsOpen}
                    />

                    {github && (
                        <GitHubDialog
                            project={project}
                            statuses={statuses}
                            github={github}
                            open={githubOpen}
                            onOpenChange={setGithubOpen}
                        />
                    )}
                </>
            )}
        </ProjectContext.Provider>
    );
}

ProjectShow.layout = (props: {
    project: Project;
    currentTeam?: { slug: string } | null;
}) => ({
    breadcrumbs: [
        {
            title: props.project.name,
            href: showProject({
                current_team: props.currentTeam?.slug,
                project: props.project.id,
            }),
        },
    ],
});
