import type { CSSProperties } from 'react';
import { useEffect, useMemo } from 'react';

const COLORS = [
    '#f43f5e',
    '#f59e0b',
    '#10b981',
    '#3b82f6',
    '#8b5cf6',
    '#ec4899',
];
const PIECES = 48;
const DURATION = 2400;

/**
 * One burst of confetti from the upper middle of the screen. It never takes
 * clicks, removes itself via `onDone`, and is hidden entirely for people
 * who prefer reduced motion.
 */
export function Confetti({ onDone }: { onDone: () => void }) {
    useEffect(() => {
        const timer = setTimeout(onDone, DURATION);

        return () => clearTimeout(timer);
    }, [onDone]);

    const pieces = useMemo(
        () =>
            Array.from({ length: PIECES }, (_, index) => {
                // Fan the pieces out over the upper half-circle.
                const angle = Math.PI * (0.1 + 0.8 * Math.random());
                const distance = 120 + Math.random() * 260;

                return {
                    id: index,
                    color: COLORS[index % COLORS.length],
                    width: 6 + Math.random() * 6,
                    height: 8 + Math.random() * 8,
                    delay: Math.random() * 120,
                    x: Math.cos(angle) * distance * 1.6,
                    y: -Math.sin(angle) * distance,
                    spin: (Math.random() - 0.5) * 1080,
                };
            }),
        [],
    );

    return (
        <div
            aria-hidden
            className="pointer-events-none fixed inset-0 z-[100] overflow-hidden"
        >
            {pieces.map((piece) => (
                <span
                    key={piece.id}
                    className="confetti-piece absolute top-1/3 left-1/2 rounded-[2px] opacity-0"
                    style={
                        {
                            width: piece.width,
                            height: piece.height,
                            backgroundColor: piece.color,
                            animationDelay: `${piece.delay}ms`,
                            '--confetti-x': `${piece.x}px`,
                            '--confetti-y': `${piece.y}px`,
                            '--confetti-spin': `${piece.spin}deg`,
                        } as CSSProperties
                    }
                />
            ))}
        </div>
    );
}
