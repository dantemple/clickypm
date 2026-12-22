export type ViewType = 'list' | 'board' | 'table' | 'gantt' | 'documents';

export type GanttZoom = 'day' | 'week' | 'month' | 'year';

/** A finish-to-start link: the successor waits for the predecessor. */
export type TaskDependency = {
    id: number;
    predecessor_id: number;
    successor_id: number;
    type: string;
    lag_days: number;
};

/** Only tables can go without groups. */
export type GroupBy = 'none' | 'status' | 'priority' | 'assignee';

export type TaskColumn =
    | 'status'
    | 'assignee'
    | 'priority'
    | 'tags'
    | 'due_date'
    | 'created_at';

/** A table column showing one of the project's custom fields. */
export type FieldColumn = `field_${number}`;

export type SortColumn = 'position' | 'title' | TaskColumn | FieldColumn;

export type SortDirection = 'asc' | 'desc';

/** Which due dates a view is narrowed to. */
export type DueFilter = 'overdue' | 'today' | 'week' | 'none';

/**
 * What a view is narrowed to. A task has to pass every kind of filter that
 * is set, and match any one of the choices within it. In `assignees` and
 * `priorities`, 0 stands for unassigned and no priority.
 */
export type TaskFilters = {
    assignees?: number[];
    priorities?: number[];
    tags?: number[];
    due?: DueFilter | null;
};

export type DocumentLabel = Tag & {
    kind: 'category' | 'tag';
    icon: string | null;
};

export type LibrarySettings = {
    layout: 'list' | 'grid';
    category: number | null;
    tags: number[];
    source: 'any' | 'document' | 'attachment' | 'screenshot';
    kind:
        | 'any'
        | 'image'
        | 'pdf'
        | 'word'
        | 'sheet'
        | 'slides'
        | 'video'
        | 'archive'
        | 'other';
    expiry: 'any' | 'none' | 'expired' | '30' | '60' | '90' | 'active';
    sort: 'newest' | 'oldest' | 'name' | 'expiry' | 'size' | 'category';
};

export type ViewSettings = {
    library?: Partial<LibrarySettings>;
    show_closed: boolean;
    filters?: TaskFilters;
    group_by?: GroupBy;
    sort?: { column: SortColumn; direction: SortDirection };
    columns?: (TaskColumn | FieldColumn)[];
    zoom?: GanttZoom;
};

export type ProjectView = {
    id: number;
    name: string;
    type: ViewType;
    settings: ViewSettings;
};

export type ProjectSummary = {
    id: number;
    name: string;
    /** Short code its tasks are keyed by, e.g. WEB in WEB-42. */
    key: string;
    color: string;
};

export type SidebarProject = ProjectSummary & {
    requests_count: number;
};

export type Project = ProjectSummary & {
    description: string | null;
    hidden_from_clients: boolean;
    archived_at: string | null;
    canDelete: boolean;
};

export type ProjectStats = ProjectSummary & {
    description: string | null;
    tasksCount: number;
    doneTasksCount: number;
    requestsCount: number;
};

export type Status = {
    id: number;
    name: string;
    color: string;
    is_done: boolean;
};

/** A label a project's tasks can carry; made up on the spot from a task. */
export type Tag = {
    id: number;
    name: string;
    color: string;
    /** How many of the project's tasks carry it; only sent with the project's tag list. */
    tasks_count?: number;
};

export type CustomFieldType =
    | 'text'
    | 'number'
    | 'date'
    | 'dropdown'
    | 'checkbox'
    | 'url';

export type CustomFieldTypeOption = {
    value: CustomFieldType;
    label: string;
};

export type CustomFieldOption = {
    id: string;
    name: string;
    color: string;
};

export type CustomField = {
    id: number;
    name: string;
    type: CustomFieldType;
    options: CustomFieldOption[];
    hidden_from_clients: boolean;
};

export type CustomFieldValue = string | number | boolean;

export type Member = {
    isOwner?: boolean;
    id: number;
    name: string;
    email: string | null;
    avatar?: string | null;
    isClient: boolean;
};

export type Priority = 1 | 2 | 3 | 4;

export type PriorityOption = {
    value: Priority;
    label: string;
};

export type Task = {
    id: number;
    project_id: number;
    /** Its number within the project: the 42 in WEB-42. */
    number: number;
    status_id: number;
    needs_triage: boolean;
    declined_at: string | null;
    decline_reason: string | null;
    title: string;
    description: string | null;
    priority: Priority | null;
    assignee_id: number | null;
    due_date: string | null;
    start_date: string | null;
    is_milestone: boolean;
    /** 0 to 100, set by hand; done tasks count as 100. */
    progress: number;
    position: number;
    created_by: { id: number; name: string } | null;
    completed_at: string | null;
    comments_count: number;
    subtasks_count: number;
    subtasks_done_count: number;
    attachments_count: number;
    /** Values keyed by custom field id; unset fields are missing. */
    custom_fields: Record<number, CustomFieldValue>;
    tags: Tag[];
    created_at: string;
    updated_at: string;
};

export type Subtask = {
    id: number;
    title: string;
    assignee_id: number | null;
    due_date: string | null;
    completed_at: string | null;
};

export type SubtaskInput = Partial<
    Pick<Subtask, 'title' | 'assignee_id' | 'due_date'> & { completed: boolean }
>;

export type Attachment = {
    id: number;
    name: string;
    size: number;
    mime_type: string | null;
    user: { id: number; name: string } | null;
    created_at: string;
    download_url: string;
    preview_url: string | null;
};

/** A file in the Documents view, wherever in the project it came from. */
export type ProjectFile = {
    version?: number;
    restricted?: boolean;
    member_ids?: number[];
    can_manage_access?: boolean;
    archived_at?: string | null;
    versions?: {
        id: number;
        version: number;
        name: string;
        user: string | null;
        uploaded_at: string;
        size: number;
        expires_on: string | null;
        url: string;
    }[];
    events?: { id: number; action: string; user: string | null; at: string }[];
    external_link?: { url: string; expires_at: string } | null;
    pdf_url?: string | null;
    notes?: string | null;
    task_generated?: boolean;
    renewal_mode?: 'email' | 'task' | 'both';
    renewals?: {
        id: number;
        number: number;
        title: string;
        expires_on: string;
        done: boolean;
    }[];
    original_name?: string;
    category_id?: number | null;
    tag_ids?: number[];
    expires_on?: string | null;
    remind_user_id?: number | null;
    remind_days?: number | null;
    reminded_at?: string | null;
    id: string;
    source: 'document' | 'attachment' | 'screenshot';
    /** Set for the project's own documents, which can be shared and deleted. */
    document_id: number | null;
    name: string;
    /** Not known for screenshots. */
    size: number | null;
    is_image: boolean;
    /** Clients can't see it. */
    team_only: boolean;
    user: { id: number; name: string } | null;
    task: { id: number; number: number; title: string } | null;
    comment_id: number | null;
    created_at: string;
    download_url: string;
    preview_url: string | null;
};

export type Activity = {
    id: number;
    type: string;
    data: Record<string, unknown>;
    user: { id: number; name: string } | null;
    created_at: string;
};

/** Someone a comment @-mentions. */
export type Mention = Pick<Member, 'id' | 'name'>;

export type TaskApproval = {
    id: string;
    state: 'pending' | 'approved' | 'changes';
    reviewer_id: number;
    requested_at: string;
    decided_at?: string;
    reason?: string | null;
};

export type SourceComment = {
    id: number;
    task_id: number;
    author: string | null;
};

export type Comment = {
    screenshot_count: number;
    linked_tasks: Pick<Task, 'id' | 'number' | 'title'>[];
    id: number;
    /** Mentions are written as `@[Name](user:id)`; see lib/mentions.ts. */
    body: string;
    is_internal: boolean;
    user: { id: number; name: string } | null;
    /** Set once the author changes the wording. */
    edited_at: string | null;
    created_at: string;
};

export type TaskInput = Partial<
    Pick<
        Task,
        | 'title'
        | 'description'
        | 'status_id'
        | 'priority'
        | 'assignee_id'
        | 'due_date'
        | 'start_date'
        | 'is_milestone'
        | 'progress'
    >
> & {
    custom_fields?: Record<number, CustomFieldValue | null>;
    /** Replaces the task's tags with these existing ones. */
    tag_ids?: number[];
    /** Names to make (where new) and add on top. */
    new_tags?: string[];
};

export type DashboardTask = Task & {
    project: ProjectSummary;
    status: Status;
};
