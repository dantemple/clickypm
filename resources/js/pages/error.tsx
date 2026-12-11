import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { home } from '@/routes';

type Status = 403 | 404 | 500 | 503;

const MESSAGES: Record<Status, { title: string; description: string }> = {
    403: {
        title: 'You don’t have access to this page',
        description:
            'If you think you should, ask the workspace owner to check your role.',
    },
    404: {
        title: 'Page not found',
        description:
            'The link may be wrong, or the page may have been moved or deleted.',
    },
    500: {
        title: 'Something went wrong',
        description:
            'That’s a problem on our side, not yours. Please try again in a moment.',
    },
    503: {
        title: 'Down for maintenance',
        description: 'We’re making some changes and will be back shortly.',
    },
};

// Trying again can fix a server error or maintenance; it can't fix a page
// that's missing or off limits, so those offer the way home instead.
const RETRYABLE: Status[] = [500, 503];

export default function ErrorPage({ status }: { status: Status }) {
    return (
        <>
            <Head title={MESSAGES[status].title} />

            <div className="flex flex-col items-center gap-4">
                {RETRYABLE.includes(status) ? (
                    <Button onClick={() => window.location.reload()}>
                        Try again
                    </Button>
                ) : (
                    <Button asChild>
                        <Link href={home()}>Back to home</Link>
                    </Button>
                )}

                <p className="text-xs text-muted-foreground">Error {status}</p>
            </div>
        </>
    );
}

ErrorPage.layout = ({ status }: { status: Status }) => MESSAGES[status];
