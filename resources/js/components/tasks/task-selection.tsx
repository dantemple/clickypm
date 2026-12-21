import { createContext, useContext, useState } from 'react';
import type { ReactNode } from 'react';
import { useProject } from '@/components/projects/project-context';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import type { Task } from '@/types';

type TaskSelection = {
    /** The ticked tasks that are on screen, in the project's order. */
    selected: Task[];
    isSelected: (task: Task) => boolean;
    /** Tick or untick these tasks, leaving the others as they are. */
    setSelected: (tasks: Task[], selected: boolean) => void;
    clear: () => void;
};

const TaskSelectionContext = createContext<TaskSelection | null>(null);

export function useTaskSelection(): TaskSelection {
    const value = useContext(TaskSelectionContext);

    if (!value) {
        throw new Error(
            'useTaskSelection must be used inside a TaskSelectionProvider',
        );
    }

    return value;
}

/**
 * Remembers which tasks are ticked. Only tasks the view is showing count, so
 * one that a filter or search hides is never changed by surprise.
 */
export function TaskSelectionProvider({
    tasks,
    children,
}: {
    /** The tasks the view is showing. */
    tasks: Task[];
    children: ReactNode;
}) {
    const [ids, setIds] = useState<Set<number>>(new Set());
    const selected = tasks.filter((task) => ids.has(task.id));

    return (
        <TaskSelectionContext.Provider
            value={{
                selected,
                isSelected: (task) => ids.has(task.id),
                setSelected: (changed, on) => {
                    const next = new Set(selected.map((task) => task.id));

                    changed.forEach((task) =>
                        on ? next.add(task.id) : next.delete(task.id),
                    );
                    setIds(next);
                },
                clear: () => setIds(new Set()),
            }}
        >
            {children}
        </TaskSelectionContext.Provider>
    );
}

/** Out of the way until the row is hovered or something is ticked. */
function checkboxClasses(selecting: boolean): string {
    return cn(
        'bg-background',
        !selecting &&
            'opacity-0 group-hover:opacity-100 focus-visible:opacity-100 pointer-coarse:opacity-100',
    );
}

export function SelectTaskCheckbox({ task }: { task: Task }) {
    const { canEdit } = useProject();
    const { selected, isSelected, setSelected } = useTaskSelection();

    if (!canEdit) {
        return null;
    }

    return (
        <Checkbox
            checked={isSelected(task)}
            aria-label={`Select ${task.title}`}
            className={checkboxClasses(selected.length > 0)}
            onClick={(event) => event.stopPropagation()}
            onCheckedChange={(checked) => setSelected([task], checked === true)}
        />
    );
}

/** Ticks or unticks a whole group or table. */
export function SelectTasksCheckbox({
    tasks,
    label,
}: {
    tasks: Task[];
    label: string;
}) {
    const { canEdit } = useProject();
    const { selected, isSelected, setSelected } = useTaskSelection();

    if (!canEdit) {
        return null;
    }

    return (
        <Checkbox
            checked={tasks.length > 0 && tasks.every(isSelected)}
            disabled={tasks.length === 0}
            aria-label={label}
            className={checkboxClasses(selected.length > 0)}
            onCheckedChange={(checked) => setSelected(tasks, checked === true)}
        />
    );
}
