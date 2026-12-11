import { useSyncExternalStore } from 'react';

/**
 * Short-lived visual effects on tasks, kept outside React state so any row,
 * card or cell showing a task can react without threading props through
 * every view.
 */
type Effect = 'completed' | 'changed';

const DURATIONS: Record<Effect, number> = {
    // Long enough for the tick and strikethrough to play.
    completed: 900,
    // Covers the short wait for fresh data plus the highlight itself.
    changed: 2200,
};

const active: Record<Effect, Map<number, ReturnType<typeof setTimeout>>> = {
    completed: new Map(),
    changed: new Map(),
};

const listeners = new Set<() => void>();

function notify(): void {
    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

function start(effect: Effect, taskId: number): void {
    clearTimeout(active[effect].get(taskId));

    active[effect].set(
        taskId,
        setTimeout(() => {
            active[effect].delete(taskId);
            notify();
        }, DURATIONS[effect]),
    );
}

/** Play the "done" animation wherever this task is on screen. */
export function celebrateCompletion(taskId: number): void {
    start('completed', taskId);
    notify();
}

/** Briefly highlight tasks that someone else just changed. */
export function flashTasks(taskIds: number[]): void {
    taskIds.forEach((taskId) => start('changed', taskId));
    notify();
}

function useEffectActive(effect: Effect, taskId: number): boolean {
    return useSyncExternalStore(
        subscribe,
        () => active[effect].has(taskId),
        () => false,
    );
}

/** True for a moment after you mark the task done. */
export function useJustCompleted(taskId: number): boolean {
    return useEffectActive('completed', taskId);
}

/** True for a moment after a teammate's change to the task arrives. */
export function useLiveFlash(taskId: number): boolean {
    return useEffectActive('changed', taskId);
}

/**
 * Classes for a task's title: struck through once done, with the line
 * animating in if it was only just completed. `sweep` draws the line left
 * to right and suits single-line text; otherwise it fades in.
 */
export function useTitleClasses(
    task: { id: number; completed_at: string | null },
    { sweep = false }: { sweep?: boolean } = {},
): string {
    const justCompleted = useJustCompleted(task.id);

    if (justCompleted) {
        return sweep
            ? 'text-muted-foreground task-strike'
            : 'text-muted-foreground task-strike-fade';
    }

    return task.completed_at ? 'text-muted-foreground line-through' : '';
}
