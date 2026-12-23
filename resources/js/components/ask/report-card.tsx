import { Link, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    ChartColumn,
    Copy,
    Download,
    Table2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    display,
    exportRows,
    reportView,
    type Report,
    type Row,
    type View,
} from '@/lib/ask-reports';
import { cn } from '@/lib/utils';
import { show } from '@/routes/projects';

function reportScope(report: Report) {
    return (
        [report.scope.project, report.scope.assignee]
            .filter(Boolean)
            .join(' · ') || 'Workspace'
    );
}

export function Reports({ reports }: { reports: Report[] }) {
    const [index, setIndex] = useState(0);
    const report = reports[index];
    const titles = reports.map((item) => reportView(item).title);
    return (
        <section
            aria-label="Reports"
            className="min-w-0 overflow-hidden rounded-xl border bg-card text-card-foreground shadow-xs"
        >
            {reports.length > 1 && (
                <div className="flex flex-wrap gap-1 border-b bg-muted/30 p-2">
                    {reports.map((item, i) => (
                        <Button
                            key={i}
                            variant={i === index ? 'secondary' : 'ghost'}
                            size="sm"
                            aria-pressed={i === index}
                            onClick={() => setIndex(i)}
                            className="max-w-full"
                        >
                            <span className="truncate">
                                {titles[i]}
                                {titles.indexOf(titles[i]) !==
                                titles.lastIndexOf(titles[i])
                                    ? ' · ' +
                                      (item.scope.project ??
                                          item.scope.assignee ??
                                          (item.type === 'project_metrics'
                                              ? item.data.period[0]
                                              : i + 1))
                                    : ''}
                            </span>
                        </Button>
                    ))}
                </div>
            )}
            <ReportCard key={index} report={report} />
        </section>
    );
}

function ReportCard({ report }: { report: Report }) {
    const { projects } = usePage().props;
    const view = reportView(report);
    const [table, setTable] = useState(report.type === 'task_risks');
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState<{
        column: number;
        direction: number;
    } | null>(null);
    const scope = reportScope(report);
    const asOf = report.data.as_of_utc.replace('T', ' ').slice(0, 16);
    const rows = table ? sortedRows(view, query, sort) : view.rows;
    const caption =
        query.trim() && table
            ? scope + ' · Filter “' + query.trim() + '”'
            : scope;
    const reference = (key: string, text: string) => {
        const [prefix, number] = key.split('-');
        const id = report.projectIds[prefix];
        const task = report.taskIds[key];
        if (!id || !projects.some((p) => p.id === id) || (number && !task))
            return text;
        return (
            <Link
                className="font-medium underline decoration-muted-foreground/40 underline-offset-4 hover:decoration-current"
                href={show.url(
                    { project: id },
                    task ? { query: { task } } : undefined,
                )}
            >
                {text}
            </Link>
        );
    };
    async function copy() {
        try {
            await navigator.clipboard.writeText(
                exportRows(view, rows, caption, asOf, false),
            );
            toast.success('Report copied');
        } catch {
            toast.error('Could not copy this report. Try downloading the CSV.');
        }
    }
    function download() {
        const file = new Blob(
            ['\uFEFF', exportRows(view, rows, caption, asOf, true)],
            { type: 'text/csv;charset=utf-8' },
        );
        const link = document.createElement('a');
        link.href = URL.createObjectURL(file);
        link.download =
            view.title.toLowerCase().replaceAll(' ', '-') +
            '-' +
            asOf.slice(0, 10) +
            '.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }
    return (
        <>
            <div className="space-y-3 p-4">
                <div>
                    <h3 className="font-semibold tracking-tight">
                        {view.title}
                    </h3>
                    <p className="mt-1 text-xs leading-5 text-muted-foreground">
                        {view.subtitle}
                    </p>
                    <p className="text-xs leading-5 text-muted-foreground">
                        {report.scope.project
                            ? reference(
                                  Object.keys(report.projectIds)[0],
                                  scope,
                              )
                            : scope}{' '}
                        · {asOf} UTC
                    </p>
                </div>
                <dl
                    className={cn(
                        'grid grid-cols-2 gap-3 rounded-lg bg-muted/50 p-3',
                        view.summary.length > 2 && 'sm:grid-cols-4',
                    )}
                >
                    {view.summary.map(([name, n]) => (
                        <div key={name}>
                            <dt className="text-xs text-muted-foreground">
                                {name}
                            </dt>
                            <dd className="text-xl font-semibold tabular-nums">
                                {n}
                            </dd>
                        </div>
                    ))}
                </dl>
                {view.progress != null && (
                    <div className="flex items-center gap-3 text-xs font-medium">
                        <span>Overall progress</span>
                        <Progress value={view.progress} />
                    </div>
                )}
                {view.note && (
                    <p className="text-xs leading-5 text-muted-foreground">
                        {view.note}
                    </p>
                )}
                {view.rows.length > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-1">
                        <div className="flex rounded-lg bg-muted p-0.5">
                            {[false, true].map((mode) => (
                                <Button
                                    key={String(mode)}
                                    variant="ghost"
                                    size="sm"
                                    aria-pressed={table === mode}
                                    onClick={() => setTable(mode)}
                                    className={cn(
                                        'h-7 gap-1 px-1.5 text-xs sm:px-2',
                                        table === mode &&
                                            'bg-background shadow-xs',
                                    )}
                                >
                                    {mode ? <Table2 /> : <ChartColumn />}
                                    {mode ? 'Table' : 'Chart'}
                                </Button>
                            ))}
                        </div>
                        <div className="flex gap-1">
                            <Button
                                variant="ghost"
                                size="sm"
                                className="gap-1 px-1.5 text-xs sm:px-2"
                                disabled={!rows.length}
                                onClick={copy}
                            >
                                <Copy />
                                Copy
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                className="gap-1 px-1.5 text-xs sm:px-2"
                                disabled={!rows.length}
                                onClick={download}
                            >
                                <Download />
                                CSV
                            </Button>
                        </div>
                    </div>
                )}
                {table && view.rows.length > 0 && (
                    <>
                        <div className="flex items-center gap-3">
                            <Input
                                type="search"
                                placeholder="Filter rows…"
                                aria-label="Filter report rows"
                                className="h-8 text-sm"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                            />
                            <span className="shrink-0 text-xs text-muted-foreground">
                                {rows.length} of {view.rows.length}
                            </span>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Sort by column or scroll across for more.{' '}
                            {query.trim() &&
                                'Copy and CSV include matching rows only.'}
                        </p>
                    </>
                )}
            </div>
            {!view.rows.length ? (
                <p className="border-t p-4 text-sm text-muted-foreground">
                    No matching{' '}
                    {report.type === 'task_risks' ? 'tasks' : 'projects'} in
                    this report.
                </p>
            ) : table ? (
                <div
                    tabIndex={0}
                    role="region"
                    aria-label={view.title + ' table'}
                    className="max-h-96 [scrollbar-width:thin] overflow-auto border-t"
                >
                    <table className="w-full text-sm tabular-nums">
                        <thead className="sticky top-0 z-10 bg-muted">
                            <tr>
                                {view.columns.map((column, i) => {
                                    const active = sort?.column === i;
                                    const Icon = active
                                        ? sort.direction === 1
                                            ? ArrowUp
                                            : ArrowDown
                                        : ArrowUpDown;
                                    return (
                                        <th
                                            key={column}
                                            aria-sort={
                                                active
                                                    ? sort.direction === 1
                                                        ? 'ascending'
                                                        : 'descending'
                                                    : 'none'
                                            }
                                            className={cn(
                                                'text-left',
                                                i === 0 &&
                                                    'sm:sticky sm:left-0 sm:z-10 sm:bg-muted',
                                            )}
                                        >
                                            <button
                                                type="button"
                                                className="flex items-center gap-1 px-3 py-2 text-xs font-medium whitespace-nowrap hover:underline"
                                                onClick={() =>
                                                    setSort({
                                                        column: i,
                                                        direction: active
                                                            ? -sort.direction
                                                            : i === 0
                                                              ? 1
                                                              : -1,
                                                    })
                                                }
                                            >
                                                {column}
                                                <Icon className="size-3" />
                                            </button>
                                        </th>
                                    );
                                })}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.map((row, i) => (
                                <tr key={i} className="hover:bg-muted/30">
                                    {row.cells.map((cell, col) => {
                                        const column = view.columns[col];
                                        const text = display(cell, column);
                                        return (
                                            <td
                                                key={column}
                                                className={cn(
                                                    'px-3 py-2.5',
                                                    col === 0
                                                        ? 'max-w-44 min-w-32 font-medium wrap-anywhere sm:sticky sm:left-0 sm:min-w-44 sm:bg-card'
                                                        : 'whitespace-nowrap',
                                                )}
                                            >
                                                {col === 0 && row.key ? (
                                                    reference(
                                                        row.key,
                                                        row.key + ' · ' + text,
                                                    )
                                                ) : column === 'Blocked by' &&
                                                  row.blockers ? (
                                                    row.blockers.map((b) => (
                                                        <div
                                                            key={b.key}
                                                            className="min-w-44 whitespace-normal"
                                                        >
                                                            {reference(
                                                                b.key,
                                                                b.key +
                                                                    ' · ' +
                                                                    b.title,
                                                            )}
                                                        </div>
                                                    ))
                                                ) : column === 'Progress' &&
                                                  typeof cell === 'number' ? (
                                                    <div className="flex min-w-28 items-center gap-2">
                                                        <Progress
                                                            value={cell}
                                                        />
                                                    </div>
                                                ) : (
                                                    text
                                                )}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {!rows.length && (
                        <p className="p-4 text-sm text-muted-foreground">
                            No matching rows.
                        </p>
                    )}
                </div>
            ) : (
                <Chart view={view} reference={reference} />
            )}
        </>
    );
}

function Progress({ value }: { value: number }) {
    return (
        <>
            <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-muted">
                <span
                    className="block h-full rounded-full bg-emerald-500"
                    style={{ width: value + '%' }}
                />
            </span>
            <span className="text-xs tabular-nums">{value}%</span>
        </>
    );
}

function Chart({
    view,
    reference,
}: {
    view: View;
    reference: (key: string, text: string) => React.ReactNode;
}) {
    const max = view.bars.reduce((n, b) => Math.max(n, ...b.values), 1);
    const colors = ['bg-indigo-500', 'bg-teal-500'];
    return (
        <figure className="border-t p-4">
            <figcaption className="mb-4 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                {view.series.map((s, i) => (
                    <span key={s} className="flex items-center gap-1.5">
                        <span className={cn('size-2 rounded-sm', colors[i])} />
                        {s}
                    </span>
                ))}
            </figcaption>
            <ul className="max-h-72 space-y-3 overflow-y-auto">
                {view.bars.map((b, i) => (
                    <li
                        key={i}
                        className="grid items-center gap-1 text-sm sm:grid-cols-[minmax(0,30%)_1fr] sm:gap-4"
                    >
                        <span className="truncate" title={b.label}>
                            {b.key ? reference(b.key, b.label) : b.label}
                        </span>
                        <div>
                            {b.values.map((v, j) => (
                                <div
                                    key={j}
                                    className="flex items-center gap-2"
                                >
                                    <span className="sr-only">
                                        {view.series[j]}
                                    </span>
                                    <span className="h-2 flex-1 rounded-sm bg-muted">
                                        <span
                                            className={cn(
                                                'block h-full rounded-sm',
                                                colors[j],
                                            )}
                                            style={{
                                                width: (100 * v) / max + '%',
                                            }}
                                        />
                                    </span>
                                    <span className="min-w-7 text-right text-xs tabular-nums">
                                        {v}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </li>
                ))}
            </ul>
        </figure>
    );
}

function sortedRows(
    view: View,
    query: string,
    sort: { column: number; direction: number } | null,
): Row[] {
    const term = query.trim().toLowerCase();
    const rows = view.rows.filter((row) =>
        [row.key, ...row.cells].join(' ').toLowerCase().includes(term),
    );
    if (!sort) return rows;
    const { column, direction } = sort;
    return rows.sort((a, b) => {
        const x = a.cells[column],
            y = b.cells[column];
        if (x === null || y === null)
            return Number(x === null) - Number(y === null);
        return (
            direction *
            (typeof x === 'number' && typeof y === 'number'
                ? x - y
                : String(x).localeCompare(String(y), undefined, {
                      numeric: true,
                  }))
        );
    });
}
