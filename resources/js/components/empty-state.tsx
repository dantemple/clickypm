import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * What a list shows when there's nothing in it: an icon, a line saying so,
 * and usually the action that would put something there.
 */
export function EmptyState({
    icon: Icon,
    title,
    description,
    children,
    compact = false,
    className,
}: {
    icon: LucideIcon;
    title: string;
    description?: ReactNode;
    /** The action, e.g. a button that creates the first item. */
    children?: ReactNode;
    /** A smaller version for menus and panels. */
    compact?: boolean;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'rise-in flex flex-col items-center text-center',
                compact
                    ? 'gap-2 px-4 py-8'
                    : 'gap-3 rounded-xl border border-dashed px-6 py-12',
                className,
            )}
        >
            <span
                aria-hidden
                className={cn(
                    'relative flex items-center justify-center rounded-full bg-primary/5 text-primary',
                    compact ? 'size-10' : 'size-14',
                )}
            >
                {/* Two faint rings give the icon a little depth. */}
                <span className="absolute -inset-2 rounded-full border border-primary/10" />
                {!compact && (
                    <span className="absolute -inset-5 rounded-full border border-primary/5" />
                )}
                <Icon
                    className={compact ? 'size-5' : 'size-6'}
                    strokeWidth={1.75}
                />
            </span>
            <div className={cn('space-y-1', !compact && 'mt-3')}>
                <p className="text-sm font-medium text-foreground">{title}</p>
                {description && (
                    <p className="mx-auto max-w-sm text-sm text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {children && <div className="mt-1">{children}</div>}
        </div>
    );
}
