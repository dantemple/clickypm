import { usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { SidebarMenuButton } from '@/components/ui/sidebar';
import { Button } from '@/components/ui/button';

export function QuickTask({
    toolbar = false,
    projectId,
}: {
    toolbar?: boolean;
    projectId?: number;
}) {
    const { projects, auth, maxUploadMegabytes, project } = usePage().props;
    const [open, setOpen] = useState(false);
    const current = projectId ?? (project as { id?: number } | undefined)?.id;
    const selected = projects.find((p) => p.id === current) ?? projects[0];
    useEffect(() => {
        if (toolbar) return;
        function onKey(e: KeyboardEvent) {
            if (
                e.key.toLowerCase() !== 'n' ||
                e.altKey ||
                e.ctrlKey ||
                e.metaKey ||
                e.shiftKey ||
                e.repeat ||
                e.defaultPrevented ||
                e.isComposing
            )
                return;
            if (
                (e.target instanceof HTMLElement &&
                    e.target.closest(
                        'input,textarea,select,[contenteditable]',
                    )) ||
                document.querySelector('[role="dialog"],[role="menu"]')
            )
                return;
            e.preventDefault();
            setOpen(true);
        }
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [toolbar]);
    if (!selected) return null;
    return (
        <>
            {toolbar ? (
                <Button size="sm" onClick={() => setOpen(true)}>
                    <Plus />
                    New task
                </Button>
            ) : (
                <SidebarMenuButton
                    tooltip="New task (N)"
                    onClick={() => setOpen(true)}
                >
                    <Plus />
                    <span>New task</span>
                    <kbd className="ml-auto text-xs text-muted-foreground">
                        N
                    </kbd>
                </SidebarMenuButton>
            )}
            {open && (
                <NewTaskDialog
                    projectId={selected.id}
                    projects={projects}
                    personalId={auth.user.id}
                    isRequest={false}
                    maxUploadMegabytes={maxUploadMegabytes}
                    open={open}
                    onOpenChange={setOpen}
                />
            )}
        </>
    );
}
