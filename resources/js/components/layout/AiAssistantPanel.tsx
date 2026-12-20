import { Link, usePage } from '@inertiajs/react';
import { AnimatePresence, m as motion } from 'framer-motion';
import { Bot, Send, X } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { getXsrfToken } from '@/lib/csrf';
import { cn } from '@/lib/utils';
import { useCartStore } from '@/stores/cartStore';
import type { Cart, SharedPageProps } from '@/types';

type ChatMessage = {
    role: 'user' | 'assistant';
    text: string;
};

/**
 * The system prompt tells the model not to reply with a markdown table in
 * this narrow chat bubble, but a smaller model doesn't follow that
 * perfectly every time (the same way it occasionally mishandles a tool
 * argument) — so this is a safety net, not the primary fix: any pipe table
 * that slips through is rewritten here as one bullet line per row (e.g.
 * "- Size: L, Color: Red, Price: ৳1,000") before display, which wraps
 * naturally at any width instead of overflowing as unbroken piped text.
 * Only reformats *display* — the raw text sent back as conversation
 * history on the next turn is untouched, so the model still sees its own
 * actual prior reply.
 */
function isPipeTableRow(line: string): boolean {
    const trimmed = line.trim();

    return (
        trimmed.startsWith('|') && trimmed.endsWith('|') && trimmed.length > 1
    );
}

function parsePipeTableRow(line: string): string[] {
    return line
        .trim()
        .slice(1, -1)
        .split('|')
        .map((cell) => cell.trim());
}

function isPipeTableSeparatorRow(cells: string[]): boolean {
    return cells.length > 0 && cells.every((cell) => /^:?-+:?$/.test(cell));
}

function convertMarkdownTablesToLists(text: string): string {
    const lines = text.split('\n');
    const output: string[] = [];
    let i = 0;

    while (i < lines.length) {
        const isHeaderStart =
            isPipeTableRow(lines[i]) &&
            i + 1 < lines.length &&
            isPipeTableRow(lines[i + 1]) &&
            isPipeTableSeparatorRow(parsePipeTableRow(lines[i + 1]));

        if (!isHeaderStart) {
            output.push(lines[i]);
            i += 1;
            continue;
        }

        const headers = parsePipeTableRow(lines[i]);
        i += 2;

        while (i < lines.length && isPipeTableRow(lines[i])) {
            const cells = parsePipeTableRow(lines[i]);
            const parts = headers
                .map((header, index) =>
                    cells[index] ? `${header}: ${cells[index]}` : null,
                )
                .filter((part): part is string => part !== null);

            output.push(`- ${parts.join(', ')}`);
            i += 1;
        }
    }

    return output.join('\n');
}

// Trailing punctuation a sentence would naturally end a URL with ("...page.",
// "(see url)") — stripped from the link itself so only the real URL is
// clickable, with the punctuation still shown right after it as plain text.
const URL_TRAILING_PUNCTUATION = /[.,!?;:)]+$/;

/** Inertia links stay inside the site; another site needs a normal link. */
function MessageLink({
    href,
    children,
}: {
    href: string;
    children: React.ReactNode;
}): React.JSX.Element {
    const className = 'underline underline-offset-2';
    const external =
        typeof window !== 'undefined' &&
        new URL(href, window.location.origin).origin !== window.location.origin;

    return external ? (
        <a
            href={href}
            target="_blank"
            rel="noopener noreferrer"
            className={className}
        >
            {children}
        </a>
    ) : (
        <Link href={href} className={className}>
            {children}
        </Link>
    );
}

function renderMessageContent(rawText: string): React.ReactNode {
    const text = convertMarkdownTablesToLists(rawText);
    // Three alternatives, tried in this order at each position: a markdown
    // link, bold text, or — since the model doesn't always wrap a URL in
    // markdown link syntax — a bare "https://..." written directly in the
    // reply. The bare-URL branch only ever matches where the first one
    // didn't, so a markdown link's own URL inside the parens is never
    // double-matched.
    const pattern =
        /\[([^\]]+)]\((https?:\/\/[^\s)]+)\)|\*\*([^*]+)\*\*|(https?:\/\/[^\s<>"')\]]+)/g;
    const nodes: React.ReactNode[] = [];
    let lastIndex = 0;
    let match: RegExpExecArray | null;
    let key = 0;

    while ((match = pattern.exec(text)) !== null) {
        if (match.index > lastIndex) {
            nodes.push(
                <Fragment key={key++}>
                    {text.slice(lastIndex, match.index)}
                </Fragment>,
            );
        }

        if (match[1] !== undefined) {
            nodes.push(
                <MessageLink key={key++} href={match[2]}>
                    {match[1]}
                </MessageLink>,
            );
        } else if (match[3] !== undefined) {
            nodes.push(<strong key={key++}>{match[3]}</strong>);
        } else {
            let url = match[4];
            const trailing = url.match(URL_TRAILING_PUNCTUATION)?.[0] ?? '';

            if (trailing !== '') {
                url = url.slice(0, -trailing.length);
            }

            nodes.push(
                <MessageLink key={key++} href={url}>
                    {url}
                </MessageLink>,
            );

            if (trailing !== '') {
                nodes.push(<Fragment key={key++}>{trailing}</Fragment>);
            }
        }

        lastIndex = pattern.lastIndex;
    }

    nodes.push(<Fragment key={key++}>{text.slice(lastIndex)}</Fragment>);

    return nodes;
}

const STORAGE_KEY = 'shoppydrive-ai-assistant-v2';

// Sent with every request so the (stateless) model has prior context —
// trimmed to the most recent turns so the payload doesn't grow without
// bound over a long conversation.
const MAX_HISTORY_MESSAGES = 20;

/** The server's own limit on one message (AiAssistantController). */
const MAX_MESSAGE_CHARS = 1000;

// `owner` is the account the conversation belongs to ('guest' when signed
// out), so logging out or switching accounts never shows the previous
// person's chat.
type StoredState = {
    owner: string;
    messages: ChatMessage[];
};

function loadStoredState(owner: string): ChatMessage[] {
    try {
        const raw = sessionStorage.getItem(STORAGE_KEY);
        const state = raw ? (JSON.parse(raw) as StoredState) : null;

        if (state !== null && state.owner !== owner) {
            sessionStorage.removeItem(STORAGE_KEY);

            return [];
        }

        return state?.messages ?? [];
    } catch {
        return [];
    }
}

function saveStoredState(state: StoredState): void {
    try {
        sessionStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch {
        // Per-viewer convenience only — fine if it can't be saved.
    }
}

const WELCOME: ChatMessage = {
    role: 'assistant',
    text: 'Hi! I can help with product questions and order status. What can I help you with?',
};

// Internal AI answers in English and Bengali, so its fixed texts show both.
const INTERNAL_WELCOME: ChatMessage = {
    role: 'assistant',
    text: 'Hi! Ask me about products, prices, delivery or your order.\nআসসালামু আলাইকুম! পণ্য, দাম, ডেলিভারি বা আপনার অর্ডার সম্পর্কে জিজ্ঞেস করুন।',
};

// The reply is shown after a short, natural pause: the typing dots stay for at
// least this long, counted from the moment the message was sent (so a reply
// that was slow anyway is never delayed further). Short answers wait about
// 600-900 ms, long ones up to 1.5 s. Nothing here slows the request itself.
const MIN_TYPING_MS = 600;
const MAX_TYPING_MS = 1500;
const REQUEST_TIMEOUT_MS = 45000;

function typingDelayFor(reply: string): number {
    return Math.min(
        MAX_TYPING_MS,
        Math.max(MIN_TYPING_MS, MIN_TYPING_MS + reply.length * 2.5),
    );
}

const TEXTS = {
    groq: {
        welcome: WELCOME,
        placeholder: 'Ask about a product or order…',
        failed: "Sorry, I couldn't reach the assistant just now. Please try again in a moment.",
        limited:
            "Sorry, I couldn't reach the assistant just now. Please try again in a moment.",
        tooLong: `Your message is too long. Please keep it under ${MAX_MESSAGE_CHARS} characters.`,
    },
    internal: {
        welcome: INTERNAL_WELCOME,
        placeholder: 'Ask here… / এখানে লিখুন…',
        failed: 'Sorry, something went wrong. Please try again in a moment.\nদুঃখিত, সমস্যা হয়েছে। একটু পরে আবার চেষ্টা করুন।',
        limited:
            'You have sent too many messages. Please try again later.\nঅনেক বেশি মেসেজ পাঠানো হয়েছে। কিছুক্ষণ পরে আবার চেষ্টা করুন।',
        tooLong: `Your message is too long. Please shorten it to under ${MAX_MESSAGE_CHARS} characters and send it again.\nআপনার মেসেজটি অনেক লম্বা। অনুগ্রহ করে ${MAX_MESSAGE_CHARS} অক্ষরের মধ্যে ছোট করে আবার পাঠান।`,
    },
};

type PanelProps = {
    open: boolean;
    onClose: () => void;
};

export default function AiAssistantPanel(props: PanelProps): React.JSX.Element {
    const userId = usePage<SharedPageProps>().props.auth.user?.id;
    const owner = userId === undefined ? 'guest' : String(userId);

    // A different account gets a fresh chat.
    return <Conversation key={owner} owner={owner} {...props} />;
}

function Conversation({
    open,
    onClose,
    owner,
}: PanelProps & { owner: string }): React.JSX.Element {
    const internal =
        usePage<SharedPageProps>().props.settings?.ai_assistant_internal;
    const texts = internal ? TEXTS.internal : TEXTS.groq;
    const [messages, setMessages] = useState<ChatMessage[]>(() => {
        const stored = loadStoredState(owner);

        return stored.length > 0 ? stored : [texts.welcome];
    });
    const [input, setInput] = useState('');
    const [sending, setSending] = useState(false);
    const listRef = useRef<HTMLDivElement>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    // `sending` is state, so two quick submits could both read it as false
    // before a re-render; the ref closes that gap.
    const inFlight = useRef(false);
    const mounted = useRef(true);

    useEffect(() => {
        mounted.current = true;

        return () => {
            mounted.current = false;
        };
    }, []);

    useEffect(() => {
        listRef.current?.scrollTo({ top: listRef.current.scrollHeight });
    }, [messages, open, sending]);

    const sendMessage = async () => {
        const text = input.trim();

        if (text === '' || sending || inFlight.current) {
            return;
        }

        // The input accepts a little more than the server does, so a long
        // paste is answered here instead of being cut off without a word.
        if (text.length > MAX_MESSAGE_CHARS) {
            setMessages((current) => [
                ...current,
                { role: 'user', text: `${text.slice(0, 120)}…` },
                { role: 'assistant', text: texts.tooLong },
            ]);

            return;
        }

        inFlight.current = true;
        const startedAt = performance.now();

        // Only real prior turns — not the local-only welcome message, which
        // the model was never a party to.
        const priorHistory = messages
            .filter((m) => m !== texts.welcome)
            .slice(-MAX_HISTORY_MESSAGES)
            .map((m) => ({ role: m.role, content: m.text }));

        const nextMessages: ChatMessage[] = [
            ...messages,
            { role: 'user', text },
        ];
        setMessages(nextMessages);
        setInput('');
        setSending(true);
        let failure = texts.failed;

        try {
            const response = await fetch(route('assistant.chat'), {
                method: 'POST',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                body: JSON.stringify({
                    message: text,
                    history: priorHistory,
                }),
            });

            if (response.status === 429) {
                failure = texts.limited;
            }

            if (response.status === 422) {
                failure = texts.tooLong;
            }

            if (!response.ok) {
                throw new Error('Request failed');
            }

            const data = (await response.json()) as {
                reply: string;
                cart: Cart | null;
            };

            const withReply: ChatMessage[] = [
                ...nextMessages,
                { role: 'assistant', text: data.reply },
            ];

            // Keep the typing dots up for the natural pause (see above).
            const wait =
                typingDelayFor(data.reply) - (performance.now() - startedAt);

            if (wait > 0) {
                await new Promise((resolve) => setTimeout(resolve, wait));
            }

            if (!mounted.current) {
                saveStoredState({ owner, messages: withReply });

                return;
            }

            setMessages(withReply);
            saveStoredState({ owner, messages: withReply });

            // The assistant modifies the customer's real, server-side cart
            // directly (add/update/coupon tools) — this is what brings that
            // change into the same browser's live cart state, the same way
            // a normal page load's cart prop would.
            if (data.cart) {
                useCartStore.getState().hydrateCart(data.cart);
            }
        } catch {
            if (mounted.current) {
                setMessages([
                    ...nextMessages,
                    {
                        role: 'assistant',
                        text: failure,
                    },
                ]);
            }
        } finally {
            inFlight.current = false;
            setSending(false);
            // Keep the caret in the chat field after sending; disabling the
            // input mid-request is what used to blur it.
            inputRef.current?.focus();
        }
    };

    return (
        <AnimatePresence>
            {open && (
                <motion.div
                    initial={{ opacity: 0, y: 24, scale: 0.95 }}
                    animate={{ opacity: 1, y: 0, scale: 1 }}
                    exit={{ opacity: 0, y: 24, scale: 0.95 }}
                    transition={{
                        type: 'spring',
                        stiffness: 420,
                        damping: 32,
                    }}
                    className="fixed right-5 bottom-24 z-[80] flex h-[min(32rem,70vh)] w-[min(22rem,calc(100vw-2.5rem))] flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200"
                >
                    <div className="flex items-center justify-between gap-2 bg-[var(--color-primary)] px-4 py-3 text-white">
                        <div className="flex items-center gap-2">
                            <Bot className="size-5" />
                            <span className="text-sm font-semibold">
                                Ask us anything
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            aria-label="Close assistant"
                            className="rounded-full p-1 transition-colors hover:bg-white/15"
                        >
                            <X className="size-4" />
                        </button>
                    </div>

                    <div
                        ref={listRef}
                        className="flex-1 space-y-3 overflow-y-auto bg-slate-50 px-4 py-4"
                    >
                        {messages.map((message, index) => (
                            <div
                                key={index}
                                className={cn(
                                    'flex',
                                    message.role === 'user'
                                        ? 'justify-end'
                                        : 'justify-start',
                                )}
                            >
                                <p
                                    className={cn(
                                        'max-w-[85%] rounded-2xl px-3.5 py-2 text-sm break-words whitespace-pre-wrap',
                                        message.role === 'user'
                                            ? 'rounded-br-sm bg-[var(--color-primary)] text-white'
                                            : 'rounded-bl-sm bg-white text-slate-700 shadow-sm ring-1 ring-slate-200',
                                    )}
                                >
                                    {renderMessageContent(message.text)}
                                </p>
                            </div>
                        ))}
                        {sending && (
                            <div
                                className="flex justify-start"
                                role="status"
                                aria-live="polite"
                            >
                                <span className="sr-only">
                                    The assistant is typing
                                </span>
                                <div
                                    aria-hidden="true"
                                    className="flex items-center gap-1 rounded-2xl rounded-bl-sm bg-white px-3.5 py-3 shadow-sm ring-1 ring-slate-200"
                                >
                                    {[0, 150, 300].map((delay) => (
                                        <span
                                            key={delay}
                                            style={{
                                                animationDelay: `${delay}ms`,
                                            }}
                                            className="size-1.5 animate-bounce rounded-full bg-slate-400 motion-reduce:animate-none"
                                        />
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            void sendMessage();
                        }}
                        className="flex items-center gap-2 border-t border-slate-200 bg-white p-3"
                    >
                        <input
                            ref={inputRef}
                            maxLength={MAX_MESSAGE_CHARS * 4}
                            value={input}
                            onChange={(e) => setInput(e.target.value)}
                            placeholder={texts.placeholder}
                            className="h-10 flex-1 rounded-full border border-slate-200 px-4 text-sm focus:ring-1 focus:ring-[var(--color-primary)] focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={sending || input.trim() === ''}
                            aria-label="Send"
                            className="flex size-10 shrink-0 items-center justify-center rounded-full bg-[var(--color-primary)] text-white disabled:opacity-40"
                        >
                            <Send className="size-4" />
                        </button>
                    </form>
                </motion.div>
            )}
        </AnimatePresence>
    );
}
