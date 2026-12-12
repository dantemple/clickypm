import { Link, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { Button } from '@/components/ui/button';
import { formatDue } from '@/lib/tasks';
import { show } from '@/routes/projects';
import type { ProjectStats } from '@/types';

export type ClientWork = {
    id: number;
    project_id: number;
    title: string;
    group: 'attention' | 'requests' | 'delivered';
    label: string;
    due: string | null;
};

const groups = [
    ['attention', 'Needs your attention'],
    ['requests', 'Your requests'],
    ['delivered', 'Recently completed'],
] as const;

export function ClientDashboard({
    projects,
    work,
    maxUploadMegabytes,
}: {
    projects: ProjectStats[];
    work: ClientWork[];
    maxUploadMegabytes: number;
}) {
    const { auth, currentTeam } = usePage().props;
    const [open, setOpen] = useState(false);
    const [expanded, setExpanded] = useState<string[]>([]);
    const byId = new Map(projects.map((project) => [project.id, project]));

    return (
        <div className="mx-auto w-full max-w-4xl space-y-7 p-4 md:p-6">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-semibold">
                        Hi, {auth.user.name.split(' ')[0]}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {currentTeam?.name}
                    </p>
                </div>
                {projects.length > 0 && (
                    <Button size="sm" onClick={() => setOpen(true)}>
                        <Plus /> Submit feedback
                    </Button>
                )}
            </header>
            {groups.map(([group, title]) => {
                const rows = work.filter((item) => item.group === group);
                if (!rows.length) return null;
                const more = expanded.includes(group);
                return (
                    <section key={group} className="space-y-2">
                        <h2 className="font-semibold">
                            {title}{' '}
                            <span className="text-sm font-normal text-muted-foreground">
                                {rows.length}
                            </span>
                        </h2>
                        <ul className="divide-y overflow-hidden rounded-xl border">
                            {(more ? rows : rows.slice(0, 5)).map((item) => {
                                const project = byId.get(item.project_id);
                                if (!project) return null;
                                return (
                                    <li key={item.id}>
                                        <Link
                                            href={show.url(
                                                { project: project.id },
                                                { query: { task: item.id } },
                                            )}
                                            className="flex items-center justify-between gap-3 px-4 py-3 text-sm hover:bg-muted/50"
                                        >
                                            <span className="min-w-0">
                                                <span className="block truncate font-medium">
                                                    {item.title}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {project.name}
                                                    {item.due &&
                                                        ' · Due ' +
                                                            formatDue(item.due)}
                                                </span>
                                            </span>
                                            <span
                                                className={
                                                    group === 'attention'
                                                        ? 'max-w-[40%] shrink-0 rounded bg-primary/10 px-2 py-1 text-right text-xs font-medium wrap-anywhere text-primary'
                                                        : 'max-w-[40%] shrink-0 text-right text-xs wrap-anywhere text-muted-foreground'
                                                }
                                            >
                                                {item.label}
                                            </span>
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                        {rows.length > 5 && (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    setExpanded(
                                        more
                                            ? expanded.filter(
                                                  (value) => value !== group,
                                              )
                                            : [...expanded, group],
                                    )
                                }
                            >
                                {more ? 'Show less' : 'Show all ' + rows.length}
                            </Button>
                        )}
                    </section>
                );
            })}
            <section className="space-y-2">
                <h2 className="font-semibold">Projects</h2>
                {!projects.length && (
                    <p className="text-sm text-muted-foreground">
                        Projects shared with you will appear here.
                    </p>
                )}
                <div className="grid gap-2 sm:grid-cols-2">
                    {projects.map((project) => (
                        <Link
                            key={project.id}
                            href={show.url({ project: project.id })}
                            className="flex min-w-0 items-center gap-2 rounded-xl border p-4 text-sm font-medium hover:bg-muted/50"
                        >
                            <span
                                className="size-2.5 shrink-0 rounded-sm"
                                style={{ backgroundColor: project.color }}
                            />
                            <span className="truncate">{project.name}</span>
                            {project.tasksCount > 0 && (
                                <span className="ml-auto shrink-0 text-xs text-muted-foreground">
                                    {project.doneTasksCount}/
                                    {project.tasksCount} done
                                </span>
                            )}
                        </Link>
                    ))}
                </div>
            </section>
            {projects.length > 0 && (
                <NewTaskDialog
                    open={open}
                    onOpenChange={setOpen}
                    isRequest
                    projectId={projects[0].id}
                    projects={projects}
                    maxUploadMegabytes={maxUploadMegabytes}
                />
            )}
        </div>
    );
}
