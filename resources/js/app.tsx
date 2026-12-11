import { createInertiaApp, router } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { configureEcho, echo } from '@laravel/echo-react';

configureEcho({
    broadcaster: 'reverb',
});

// Tag every Inertia request with this tab's WebSocket id, so the server's
// live updates go to everyone except the person who made the change.
router.on('before', (event) => {
    const socketId = echo().socketId();

    if (socketId) {
        event.detail.visit.headers['X-Socket-ID'] = socketId;
    }
});

const appName = import.meta.env.VITE_APP_NAME || 'ClickyPM';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name.startsWith('auth/'):
            case name === 'no-workspace':
            // Errors can happen before anyone is signed in or any shared
            // data is loaded, so they get the layout that needs neither.
            case name === 'error':
                return AuthLayout;
            case name.startsWith('settings/'):
            case name.startsWith('teams/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    defaults: {
        // Cross-fade when moving to another page or view. Saves, background
        // refreshes and opening a task swap part of the page in place, and
        // would flicker if they faded too.
        visitOptions: (_href, options) => {
            const navigating =
                (options.method ?? 'get') === 'get' &&
                !options.only?.length &&
                !options.except?.length &&
                !options.preserveState &&
                !options.async;

            return navigating ? { viewTransition: true } : {};
        },
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
