import { useSyncExternalStore } from 'react';

function belowBreakpoint(width: number) {
    const mql =
        typeof window === 'undefined'
            ? undefined
            : window.matchMedia(`(max-width: ${width - 1}px)`);

    function mediaQueryListener(
        callback: (event: MediaQueryListEvent) => void,
    ) {
        if (!mql) {
            return () => {};
        }

        mql.addEventListener('change', callback);

        return () => {
            mql.removeEventListener('change', callback);
        };
    }

    function isSmallerThanBreakpoint(): boolean {
        return mql?.matches ?? false;
    }

    function getServerSnapshot(): boolean {
        return false;
    }

    return function useBelowBreakpoint(): boolean {
        return useSyncExternalStore(
            mediaQueryListener,
            isSmallerThanBreakpoint,
            getServerSnapshot,
        );
    };
}
export const useIsMobile = belowBreakpoint(768);
export const useIsCompact = belowBreakpoint(1024);
