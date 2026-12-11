import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowUp,
    CalendarClock,
    CircleCheck,
    Search,
    SquarePen,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import type { FormEvent, KeyboardEvent, ReactNode } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { ask } from '@/routes';
import { answer as answerRoute } from '@/routes/ask';

type Suggestion = {
    icon: LucideIcon;
    title: string;
    /** Shown under the title, and what goes into the box when it's picked. */
    prompt: string;
};

const SUGGESTIONS: Suggestion[] = [
    {
        icon: CircleCheck,
        title: 'Project update',
        prompt: 'Summarise the active work in each project.',
    },
    {
        icon: CalendarClock,
        title: 'My week',
        prompt: 'What is due for me in the next 7 days?',
    },
    {
        icon: Search,
        title: 'Find open work',
        prompt: 'Which open tasks have nobody assigned?',
    },
    {
        icon: TriangleAlert,
        title: 'Overdue',
        prompt: 'Which tasks are overdue, and who has them?',
    },
];

/** One side of the conversation. */
type Turn = {
    role: 'user' | 'assistant';
    content: string;
    /** Where each task key in an answer leads, e.g. { 'WEB-42': '/acme/…' }. */
    tasks?: Record<string, string>;
};

/** What the server sends while it works on an answer, as server-sent events. */
type AnswerEvent =
    | { event: 'lookup'; data: { tool: string } }
    | { event: 'text'; data: { text: string } }
    | {
          event: 'done';
          data: { answer: string; tasks: Record<string, string> };
      }
    | { event: 'error'; data: { message: string } };

/** What to say while each kind of lookup runs. */
const LOOKUPS: Record<string, string> = {
    find_tasks: 'Looking up tasks…',
    get_task: 'Reading a task…',
    search_text: 'Searching the workspace…',
    list_projects: 'Checking your projects…',
    recent_activity: 'Checking recent activity…',
};

const WORKING = 'Looking through your workspace…';
const FAILED = 'The answer didn’t come through. Try again in a moment.';

/** Reads a server-sent event stream, one parsed event at a time. */
async function* events(
    body: ReadableStream<Uint8Array>,
): AsyncGenerator<AnswerEvent> {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    for (;;) {
        const { value, done } = await reader.read();

        if (done) {
            return;
        }

        buffer += decoder.decode(value, { stream: true });

        // Events are separated by a blank line.
        for (
            let gap = buffer.indexOf('\n\n');
            gap !== -1;
            gap = buffer.indexOf('\n\n')
        ) {
            const lines = buffer.slice(0, gap).split('\n');
            buffer = buffer.slice(gap + 2);

            const event = lines
                .find((line) => line.startsWith('event:'))
                ?.slice(6)
                .trim();
            const data = lines
                .filter((line) => line.startsWith('data:'))
                .map((line) => line.slice(5).trimStart())
                .join('\n');

            if (event && data) {
                yield { event, data: JSON.parse(data) } as AnswerEvent;
            }
        }
    }
}

/** The most turns sent back with a question; older ones drop off. */
const MAX_TURNS = 30;

/** Laravel's CSRF token, which it also keeps in a cookie for requests like this. */
function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * A line of an answer with its **bold** runs and task keys (WEB-42) picked
 * out. Keys the server recognised become links to the task.
 */
function inline(text: string, tasks: Record<string, string>): ReactNode[] {
    return text
        .split(/(\*\*[^*\n]+\*\*|\b[A-Za-z][A-Za-z0-9]{1,9}-\d{1,9}\b)/g)
        .map((part, index) => {
            if (
                part.startsWith('**') &&
                part.endsWith('**') &&
                part.length > 4
            ) {
                return (
                    <strong key={index} className="font-semibold">
                        {inline(part.slice(2, -2), tasks)}
                    </strong>
                );
            }

            const url = tasks[part.toUpperCase()];

            return url ? (
                <Link
                    key={index}
                    href={url}
                    className="font-medium underline decoration-foreground/30 underline-offset-2 hover:decoration-foreground"
                >
                    {part}
                </Link>
            ) : (
                <Fragment key={index}>{part}</Fragment>
            );
        });
}

/**
 * An answer as paragraphs and bulleted lists. The assistant is asked to
 * write nothing fancier than "- " bullets and **bold**.
 */
function Answer({ turn }: { turn: Turn }) {
    const tasks = turn.tasks ?? {};
    const blocks: { list: boolean; lines: string[] }[] = [];

    for (const raw of turn.content.split('\n')) {
        const line = raw.trim();
        const bullet = line.match(/^(?:[-*•]|\d+[.)])\s+(.*)$/);

        if (line === '') {
            blocks.push({ list: false, lines: [] });
        } else if (bullet) {
            const last = blocks.at(-1);

            if (last?.list) {
                last.lines.push(bullet[1]);
            } else {
                blocks.push({ list: true, lines: [bullet[1]] });
            }
        } else {
            const last = blocks.at(-1);

            if (last && !last.list && last.lines.length > 0) {
                last.lines.push(line);
            } else {
                blocks.push({ list: false, lines: [line] });
            }
        }
    }

    return (
        <div className="space-y-3 leading-relaxed">
            {blocks
                .filter((block) => block.lines.length > 0)
                .map((block, index) =>
                    block.list ? (
                        <ul key={index} className="list-disc space-y-1.5 pl-5">
                            {block.lines.map((line, item) => (
                                <li key={item}>{inline(line, tasks)}</li>
                            ))}
                        </ul>
                    ) : (
                        <p key={index}>
                            {block.lines.map((line, item) => (
                                <Fragment key={item}>
                                    {item > 0 && <br />}
                                    {inline(line, tasks)}
                                </Fragment>
                            ))}
                        </p>
                    ),
                )}
        </div>
    );
}

/** Where people put questions about the workspace's projects and tasks. */
export default function Ask({ configured }: { configured: boolean }) {
    const { name, currentTeam } = usePage().props;
    const [question, setQuestion] = useState('');
    const [turns, setTurns] = useState<Turn[]>([]);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // The answer on its way: what has been written so far, and before any
    // of it arrives, what is being looked up.
    const [draft, setDraft] = useState('');
    const [status, setStatus] = useState(WORKING);
    const input = useRef<HTMLTextAreaElement>(null);
    const end = useRef<HTMLDivElement>(null);
    // Lets "New chat" drop an answer that is still on its way.
    const request = useRef<AbortController | null>(null);

    const started = turns.length > 0;
    const canSend = configured && !pending && question.trim().length > 0;

    // Keep the newest turn, or the "thinking" line, in view.
    useEffect(() => {
        end.current?.scrollIntoView({ block: 'end' });
    }, [turns, pending, error, draft, status]);

    useEffect(() => () => request.current?.abort(), []);

    const send = async (text: string) => {
        const next: Turn[] = [...turns, { role: 'user', content: text }];
        const controller = new AbortController();

        request.current = controller;
        setTurns(next);
        setQuestion('');
        setError(null);
        setDraft('');
        setStatus(WORKING);
        setPending(true);

        try {
            const response = await fetch(answerRoute.url(currentTeam?.slug), {
                method: 'POST',
                headers: {
                    Accept: 'text/event-stream, application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    messages: next
                        .slice(-MAX_TURNS)
                        .map(({ role, content }) => ({ role, content })),
                }),
                signal: controller.signal,
            });

            // Refusals before any answer starts (limits, validation) are plain JSON.
            if (!response.ok || !response.body) {
                const body = (await response.json().catch(() => null)) as {
                    message?: string;
                } | null;

                setError(body?.message ?? FAILED);

                return;
            }

            let written = '';
            let finished = false;

            for await (const update of events(response.body)) {
                if (update.event === 'text') {
                    written += update.data.text;
                    setDraft(written);
                } else if (update.event === 'lookup') {
                    // Anything said before a lookup was thinking aloud, not the answer.
                    written = '';
                    setDraft('');
                    setStatus(LOOKUPS[update.data.tool] ?? WORKING);
                } else if (update.event === 'done') {
                    finished = true;
                    setTurns([
                        ...next,
                        {
                            role: 'assistant',
                            content: update.data.answer,
                            tasks: update.data.tasks,
                        },
                    ]);
                } else if (update.event === 'error') {
                    finished = true;
                    setError(update.data.message);
                }
            }

            if (!finished) {
                setError(FAILED);
            }
        } catch {
            if (!controller.signal.aborted) {
                setError(
                    'The answer didn’t come through. Check your connection and try again.',
                );
            }
        } finally {
            if (request.current === controller) {
                request.current = null;
                setPending(false);
            }
        }
    };

    const submit = (event?: FormEvent) => {
        event?.preventDefault();

        if (canSend) {
            void send(question.trim());
        }
    };

    // Enter sends, Shift+Enter starts a new line.
    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (
            event.key === 'Enter' &&
            !event.shiftKey &&
            !event.nativeEvent.isComposing
        ) {
            event.preventDefault();
            submit();
        }
    };

    const pick = (suggestion: Suggestion) => {
        setQuestion(suggestion.prompt);
        input.current?.focus();
    };

    const startOver = () => {
        request.current?.abort();
        request.current = null;
        setTurns([]);
        setDraft('');
        setPending(false);
        setError(null);
        setQuestion('');
        input.current?.focus();
    };

    // The same box opens the page and then sits under the conversation.
    const composer = (
        <form
            onSubmit={submit}
            className="relative rounded-[1.75rem] bg-sidebar-gradient p-2.5"
        >
            <div className="rounded-[1.25rem] border bg-background shadow-sm transition-shadow focus-within:shadow-md">
                <textarea
                    ref={input}
                    value={question}
                    onChange={(event) => setQuestion(event.target.value)}
                    onKeyDown={onKeyDown}
                    rows={started ? 1 : 3}
                    maxLength={4000}
                    autoFocus
                    aria-label="Your question"
                    placeholder={
                        started
                            ? 'Ask a follow-up'
                            : 'Ask about your workspace. What do you want to find?'
                    }
                    className="block w-full resize-none bg-transparent px-5 pt-4 text-base outline-none placeholder:text-muted-foreground"
                />
                <div className="flex items-center justify-between gap-3 px-3 pb-3">
                    <p className="pl-2 text-xs text-muted-foreground">
                        {configured
                            ? 'Enter to send, Shift+Enter for a new line'
                            : 'Answers aren’t set up on this server yet. It needs an Anthropic API key.'}
                    </p>
                    <Button
                        type="submit"
                        size="icon"
                        className="rounded-full"
                        disabled={!canSend}
                        aria-label="Send"
                    >
                        <ArrowUp />
                    </Button>
                </div>
            </div>
        </form>
    );

    if (started) {
        return (
            <>
                <Head title="Ask" />

                <div className="mx-auto flex min-h-[calc(100vh-5rem)] w-full max-w-3xl flex-col px-4">
                    <div className="flex items-center justify-between py-3">
                        <h1 className="text-sm font-medium text-muted-foreground">
                            Ask {name}
                        </h1>
                        <Button variant="ghost" size="sm" onClick={startOver}>
                            <SquarePen />
                            New chat
                        </Button>
                    </div>

                    <div className="flex-1 space-y-6 pb-6" aria-live="polite">
                        {turns.map((turn, index) =>
                            turn.role === 'user' ? (
                                <div key={index} className="flex justify-end">
                                    <p className="rise-in max-w-[85%] rounded-2xl rounded-br-md bg-muted px-4 py-2.5 whitespace-pre-wrap">
                                        {turn.content}
                                    </p>
                                </div>
                            ) : (
                                <div key={index} className="flex gap-3">
                                    <AppLogoIcon
                                        className="mt-0.5 size-6 shrink-0"
                                        aria-hidden
                                    />
                                    <div className="min-w-0 flex-1">
                                        <Answer turn={turn} />
                                    </div>
                                </div>
                            ),
                        )}

                        {pending &&
                            (draft ? (
                                <div className="flex gap-3">
                                    <AppLogoIcon
                                        className="mt-0.5 size-6 shrink-0"
                                        aria-hidden
                                    />
                                    <div className="min-w-0 flex-1">
                                        <Answer
                                            turn={{
                                                role: 'assistant',
                                                content: draft,
                                            }}
                                        />
                                    </div>
                                </div>
                            ) : (
                                <div className="flex items-center gap-3 text-sm text-muted-foreground">
                                    <AppLogoIcon
                                        className="size-6 shrink-0"
                                        aria-hidden
                                    />
                                    <Spinner aria-label="Working on it" />
                                    {status}
                                </div>
                            ))}

                        {error && (
                            <p
                                role="alert"
                                className={cn(
                                    'rounded-xl border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm',
                                )}
                            >
                                {error}
                            </p>
                        )}

                        <div ref={end} />
                    </div>

                    <div className="sticky bottom-0 bg-background pb-4">
                        {composer}
                    </div>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Ask" />

            <div className="relative mx-auto flex w-full max-w-3xl flex-col px-4 pt-[min(12vh,7rem)] pb-12">
                {/* A soft glow in the logo's colours behind the heading. */}
                <div
                    aria-hidden
                    className="pointer-events-none absolute top-8 left-1/2 h-48 w-96 max-w-full -translate-x-1/2 rounded-full bg-linear-to-r from-[#FFBE00]/20 via-[#F35047]/15 to-[#D90E5D]/20 blur-3xl"
                />

                <div className="rise-in relative flex flex-col items-center text-center">
                    <AppLogoIcon className="size-20" aria-hidden />
                    <h1 className="mt-4 text-4xl font-semibold tracking-tight">
                        Ask {name}
                    </h1>
                    <p className="mt-2 text-muted-foreground">
                        Answers drawn from your projects, tasks and comments.
                    </p>
                </div>

                {/* The tinted frame takes the sidebar colour chosen under
                    Settings > Appearance. */}
                <div className="rise-in mt-10">{composer}</div>

                <div className="rise-in mt-6 grid grid-cols-2 gap-3 md:grid-cols-4">
                    {SUGGESTIONS.map((suggestion) => (
                        <button
                            key={suggestion.title}
                            type="button"
                            onClick={() => pick(suggestion)}
                            className="rounded-xl border bg-background p-4 text-left transition hover:-translate-y-0.5 hover:shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            <suggestion.icon
                                className="size-5 text-muted-foreground"
                                strokeWidth={1.75}
                            />
                            <p className="mt-2 truncate text-sm font-medium">
                                {suggestion.title}
                            </p>
                            <p className="truncate text-sm text-muted-foreground">
                                {suggestion.prompt}
                            </p>
                        </button>
                    ))}
                </div>
            </div>
        </>
    );
}

Ask.layout = {
    breadcrumbs: [{ title: 'Ask', href: ask() }],
};
