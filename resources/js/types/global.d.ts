import type { Auth } from '@/types/auth';
import type { SidebarProject } from '@/types/projects';
import type { Team } from '@/types/teams';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            currentTeam: Team | null;
            teams: Team[];
            projects: SidebarProject[];
            maxUploadMegabytes: number;
            archivedProjectsCount: number;
            unreadNotificationsCount: number;
            [key: string]: unknown;
        };
    }
}
