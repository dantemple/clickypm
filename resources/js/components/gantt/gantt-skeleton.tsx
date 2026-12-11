import { Skeleton } from '@/components/ui/skeleton';

// Offsets and widths (in %) that look like a plausible schedule.
const BARS = [
    [4, 28],
    [18, 22],
    [30, 34],
    [12, 18],
    [46, 30],
    [58, 20],
    [38, 26],
];

/** The outline of a Gantt chart, shown while the chart itself loads. */
export function GanttSkeleton() {
    return (
        <div
            role="status"
            aria-label="Loading chart"
            className="flex h-full min-h-64 overflow-hidden rounded-lg border"
        >
            <div className="hidden w-56 shrink-0 space-y-4 border-r p-4 sm:block">
                {BARS.map((_, index) => (
                    <Skeleton key={index} className="h-4 w-full" />
                ))}
            </div>
            <div className="flex-1 space-y-4 p-4">
                {BARS.map(([offset, width], index) => (
                    <Skeleton
                        key={index}
                        className="h-4"
                        style={{ marginLeft: `${offset}%`, width: `${width}%` }}
                    />
                ))}
            </div>
        </div>
    );
}
