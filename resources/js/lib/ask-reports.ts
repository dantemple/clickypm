type Metrics = {
    now: {
        total: number;
        open: number;
        done: number;
        percent_done: number | null;
        overdue: number;
        unassigned_open: number;
    };
    period: { created: number; completed: number };
    previous_period: { created: number; completed: number };
    completion_change: number;
    completion_change_percent: number | null;
};
type Load = {
    open: number;
    overdue: number;
    due_next_7_days: number;
    undated: number;
};
type Assignment = { tasks: Load & { urgent: number }; subtasks: Load };
type Reference = { key: string; title: string };
type RiskTask = Reference & {
    assignee: string | null;
    due_date: string | null;
    priority: string | null;
    blocked_by?: Reference[];
    last_activity_utc?: string;
};

export type Report = {
    scope: { project?: string; assignee?: string };
    projectIds: Record<string, number>;
    taskIds: Record<string, number>;
} & (
    | {
          type: 'project_metrics';
          data: {
              as_of_utc: string;
              period: string[];
              previous_period: string[];
              totals: Metrics;
              projects: (Metrics & { key: string; name: string })[];
          };
      }
    | {
          type: 'team_workload';
          data: {
              as_of_utc: string;
              totals: Assignment;
              assignments: (Assignment & { name: string; role?: string })[];
          };
      }
    | {
          type: 'task_risks';
          data: {
              as_of_utc: string;
              risk: 'overdue' | 'stalled' | 'blocked';
              total: number;
              shown: number;
              inactive_days_at_least?: number;
              by_project: Record<string, number>;
              tasks: RiskTask[];
          };
      }
);
type Value = string | number | null;
export type Row = { cells: Value[]; key?: string; blockers?: Reference[] };
export type View = {
    title: string;
    subtitle: string;
    note: string;
    summary: [string, number][];
    progress?: number | null;
    columns: string[];
    rows: Row[];
    series: string[];
    bars: { label: string; key?: string; values: number[] }[];
};

export function reportView(report: Report): View {
    if (report.type === 'project_metrics') {
        const { totals, projects, period, previous_period } = report.data;
        const dates = period.join(' – ');
        const previous = previous_period.join(' – ');
        return {
            title: 'Project performance',
            subtitle: dates + ' vs ' + previous,
            note: 'Progress uses current tasks. Completed counts use the latest completion date and exclude reopened tasks.',
            progress: totals.now.percent_done,
            summary: [
                ['Open', totals.now.open],
                ['Overdue', totals.now.overdue],
                ['Completed in period', totals.period.completed],
                ['Previously', totals.previous_period.completed],
            ],
            series: ['Completed', 'Previous period'],
            bars: projects.map((p) => ({
                label: p.name,
                key: p.key,
                values: [p.period.completed, p.previous_period.completed],
            })),
            columns: [
                'Project',
                'Progress',
                'Open',
                'Done',
                'Overdue',
                'Unassigned',
                'Created',
                'Completed',
                'Previous created',
                'Previous completed',
                'Change',
                'Change %',
            ],
            rows: projects.map((p) => ({
                key: p.key,
                cells: [
                    p.name,
                    p.now.percent_done,
                    p.now.open,
                    p.now.done,
                    p.now.overdue,
                    p.now.unassigned_open,
                    p.period.created,
                    p.period.completed,
                    p.previous_period.created,
                    p.previous_period.completed,
                    p.completion_change,
                    p.completion_change_percent,
                ],
            })),
        };
    }
    if (report.type === 'team_workload') {
        const { totals, assignments } = report.data;
        return {
            title: 'Team workload',
            subtitle: 'Open assignments by person',
            note: 'Tasks and subtasks are counted separately. Counts do not measure hours or capacity.',
            summary: [
                ['Tasks', totals.tasks.open],
                ['Overdue tasks', totals.tasks.overdue],
                ['Urgent tasks', totals.tasks.urgent],
                ['Subtasks', totals.subtasks.open],
            ],
            series: ['Open tasks', 'Open subtasks'],
            bars: assignments.map((a) => ({
                label: a.name,
                values: [a.tasks.open, a.subtasks.open],
            })),
            columns: [
                'Assignee',
                'Tasks',
                'Overdue',
                'Urgent',
                'Due in 7 days',
                'Undated',
                'Subtasks',
                'Overdue subtasks',
                'Subtasks due in 7 days',
                'Undated subtasks',
                'Role',
            ],
            rows: assignments.map((a) => ({
                cells: [
                    a.name,
                    a.tasks.open,
                    a.tasks.overdue,
                    a.tasks.urgent,
                    a.tasks.due_next_7_days,
                    a.tasks.undated,
                    a.subtasks.open,
                    a.subtasks.overdue,
                    a.subtasks.due_next_7_days,
                    a.subtasks.undated,
                    a.role ?? null,
                ],
            })),
        };
    }
    const { risk, total, shown, by_project, tasks, inactive_days_at_least } =
        report.data;
    const title = {
        overdue: 'Overdue tasks',
        blocked: 'Blocked tasks',
        stalled: 'Stalled tasks',
    }[risk];
    const projects = Object.entries(by_project)
        .filter(([, n]) => n > 0)
        .sort((a, b) => b[1] - a[1]);
    return {
        title,
        subtitle:
            risk === 'stalled'
                ? 'No activity for at least ' + inactive_days_at_least + ' days'
                : risk === 'blocked'
                  ? 'Waiting on unfinished tasks'
                  : 'Open past their due date',
        note:
            shown < total
                ? 'Chart covers all ' +
                  total +
                  ' tasks. The table and export include the first ' +
                  shown +
                  ' by due date.'
                : '',
        summary: [
            ['Tasks', total],
            ['Projects affected', projects.length],
        ],
        series: [title],
        bars: projects.map(([key, n]) => ({ label: key, key, values: [n] })),
        columns: [
            'Task',
            'Assignee',
            'Due',
            'Priority',
            ...(risk === 'blocked'
                ? ['Blocked by']
                : risk === 'stalled'
                  ? ['Last activity (UTC)']
                  : []),
        ],
        rows: tasks.map((t) => ({
            key: t.key,
            blockers: t.blocked_by,
            cells: [
                t.title,
                t.assignee,
                t.due_date,
                t.priority,
                ...(risk === 'blocked'
                    ? [
                          t.blocked_by
                              ?.map((b) => b.key + ' ' + b.title)
                              .join(', ') ?? null,
                      ]
                    : risk === 'stalled'
                      ? [t.last_activity_utc ?? null]
                      : []),
            ],
        })),
    };
}

export function display(value: Value, column: string) {
    if (value === null) return '—';
    return (
        String(value) + (['Progress', 'Change %'].includes(column) ? '%' : '')
    );
}

// Quoting handles commas and newlines. Neutralise formulas in user-authored text.
function safeCell(value: Value) {
    const raw = String(value ?? '');
    return typeof value === 'string' && /^[\s\uFEFF]*[=+@-]/.test(raw)
        ? "'" + raw
        : raw;
}

function escapeCell(value: Value) {
    return '"' + safeCell(value).replaceAll('"', '""') + '"';
}

export function exportRows(
    view: View,
    rows: Row[],
    scope: string,
    asOf: string,
    csv: boolean,
) {
    const refs = rows.some((row) => row.key);
    const header = [...(refs ? ['Key'] : []), ...view.columns];
    const values = rows.map((row) => [
        ...(refs ? [row.key ?? ''] : []),
        ...row.cells,
    ]);
    const totals =
        'Full report · ' +
        view.summary.map(([label, n]) => label + ' ' + n).join(' · ') +
        (view.progress != null ? ' · Progress ' + view.progress + '%' : '');
    if (csv) {
        const context = [
            'Report',
            'Scope',
            'As of (UTC)',
            'Details',
            'Notes',
            'Full report totals',
        ];
        return [
            [...header, ...context],
            ...values.map((row) => [
                ...row,
                view.title,
                scope,
                asOf,
                view.subtitle,
                view.note,
                totals,
            ]),
        ]
            .map((line) => line.map(escapeCell).join(','))
            .join('\r\n');
    }
    return [
        view.title + ' · ' + scope,
        view.subtitle,
        'As of ' + asOf + ' UTC',
        totals,
        view.note,
        header.join('\t'),
        ...values.map((row) =>
            row
                .map((v, i) =>
                    (typeof v === 'string'
                        ? safeCell(v)
                        : display(v, header[i])
                    ).replace(/[\t\r\n]+/g, ' '),
                )
                .join('\t'),
        ),
    ]
        .filter(Boolean)
        .join('\n');
}
