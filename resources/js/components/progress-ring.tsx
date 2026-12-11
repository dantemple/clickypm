import type { CSSProperties, ReactNode } from 'react';
import { cn } from '@/lib/utils';

const SIZE = 100;
const STROKE = 10;
const RADIUS = (SIZE - STROKE) / 2;
const LENGTH = 2 * Math.PI * RADIUS;

/**
 * A circular progress meter. It takes its colour from the text colour
 * unless `color` is given, and shows `children` in the middle.
 */
export function ProgressRing({
    percent,
    color = 'currentColor',
    label,
    children,
    className,
}: {
    percent: number;
    color?: string;
    /** Read out by screen readers, e.g. "5 of 12 tasks done". */
    label: string;
    children?: ReactNode;
    className?: string;
}) {
    const clamped = Math.min(100, Math.max(0, percent));

    return (
        <div
            role="img"
            aria-label={label}
            className={cn('relative size-24 shrink-0', className)}
        >
            <svg
                viewBox={`0 0 ${SIZE} ${SIZE}`}
                className="size-full -rotate-90"
            >
                <circle
                    cx={SIZE / 2}
                    cy={SIZE / 2}
                    r={RADIUS}
                    fill="none"
                    stroke={color}
                    strokeOpacity={0.18}
                    strokeWidth={STROKE}
                />
                {clamped > 0 && (
                    <circle
                        cx={SIZE / 2}
                        cy={SIZE / 2}
                        r={RADIUS}
                        fill="none"
                        stroke={color}
                        strokeWidth={STROKE}
                        strokeLinecap="round"
                        strokeDasharray={LENGTH}
                        strokeDashoffset={LENGTH * (1 - clamped / 100)}
                        className="ring-fill"
                        style={{ '--ring-length': LENGTH } as CSSProperties}
                    />
                )}
            </svg>
            {children && (
                <div className="absolute inset-0 flex items-center justify-center">
                    {children}
                </div>
            )}
        </div>
    );
}
