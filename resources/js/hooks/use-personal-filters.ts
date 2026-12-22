import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

/** Browser-only preferences must never follow a workspace, view or account switch. */
export function usePersonalFilters<T extends object>(scope: string) {
    const { auth, currentTeam } = usePage().props;
    const key =
        'clickypm.filters.' +
        auth.user.id +
        '.' +
        currentTeam?.id +
        '.' +
        scope;
    const [value, setValue] = useState<{ key: string; filters: T } | null>(
        null,
    );
    useEffect(() => {
        try {
            const raw = localStorage.getItem(key);
            if (raw) setValue({ key, filters: JSON.parse(raw) });
            else setValue(null);
        } catch {
            setValue(null);
        }
    }, [key]);
    function save(filters: T | null) {
        try {
            if (filters) localStorage.setItem(key, JSON.stringify(filters));
            else localStorage.removeItem(key);
            setValue(filters ? { key, filters } : null);
            toast.success(
                filters
                    ? 'Personal filters saved in this browser'
                    : 'Personal filters removed',
            );
            return true;
        } catch {
            toast.error('Unable to save filters in this browser');
            return false;
        }
    }
    return [value?.key === key ? value.filters : null, save] as const;
}
