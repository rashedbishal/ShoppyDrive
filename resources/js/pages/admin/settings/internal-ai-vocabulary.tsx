import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import InternalAiHybridPanel from '@/components/admin/internal-ai-hybrid-panel';
import type { HybridProps } from '@/components/admin/internal-ai-hybrid-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

type Term = {
    id: number;
    term: string;
    canonical: string;
    language: string;
    type: string;
    category: string | null;
    source: string;
    source_ref: string | null;
    license: string | null;
    confidence: number;
    status: string;
    reason: string | null;
    verified: string | null;
    context_words: string[];
};

type Subject = { id: number; name: string };

type Props = {
    terms: {
        data: Term[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { status: string; q: string };
    stats: {
        active: number;
        pending: number;
        rejected: number;
        deactivated: number;
        runs_ok: number;
        runs_failed: number;
        last_run: string | null;
        enabled: boolean;
    };
    failures: {
        id: number;
        subject_type: string;
        subject_id: number;
        error: string | null;
        attempts: number;
        created_at: string;
    }[];
    subjects: Record<string, Subject[]>;
    hybrid: HybridProps;
};

const BASE = '/admin/settings/ai-assistant/vocabulary';
const LANGUAGES: Record<string, string> = {
    en: 'English',
    bn: 'Bengali',
    bl: 'Banglish',
};
const STATUSES = [
    '',
    'pending',
    'provisional',
    'active',
    'rejected',
    'deactivated',
];

export default function InternalAiVocabulary({
    terms,
    filters,
    stats,
    failures,
    subjects,
    hybrid,
}: Props) {
    const [type, setType] = useState('category');
    const [id, setId] = useState('');
    const [q, setQ] = useState(filters.q);

    const [context, setContext] = useState<Record<number, string>>({});
    const errors = usePage().props.errors as Record<string, string>;

    const decide = (term: Term, decision: string) =>
        router.post(
            `${BASE}/terms/${term.id}/${decision}`,
            decision === 'approve' || decision === 'activate'
                ? {
                      context_words:
                          context[term.id] ?? term.context_words.join(', '),
                  }
                : {},
            { preserveScroll: true },
        );

    const show = (status: string, search: string) =>
        router.get(
            BASE,
            { status, q: search },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title="Vocabulary discovery" />
            <div className="space-y-6 p-6">
                <div>
                    <Link
                        href="/admin/settings/ai-assistant"
                        className="text-sm text-brand underline underline-offset-2"
                    >
                        Back to AI Assistant
                    </Link>
                    <h1 className="mt-2 text-xl font-semibold text-slate-800">
                        Vocabulary discovery
                    </h1>
                    <p className="mt-1 text-sm text-slate-600">
                        The Internal AI learns extra ways to say your category,
                        brand and attribute names from Wikidata and Wikipedia
                        (words only, never products, prices or stock). Safe,
                        confident words are used at once; anything doubtful
                        waits here for you. The assistant works the same when
                        these sources are down.
                    </p>
                    {!stats.enabled && (
                        <p className="mt-2 text-sm text-amber-700">
                            Automatic discovery is switched off on this server.
                        </p>
                    )}
                </div>

                <InternalAiHybridPanel hybrid={hybrid} />

                <div className="grid grid-cols-2 gap-3 md:grid-cols-6">
                    {[
                        ['Active', stats.active],
                        ['Waiting for review', stats.pending],
                        ['Rejected', stats.rejected],
                        ['Switched off', stats.deactivated],
                        ['Runs done', stats.runs_ok],
                        ['Runs failed', stats.runs_failed],
                    ].map(([label, value]) => (
                        <Card key={label} className="shadow-sm">
                            <CardContent className="p-3">
                                <div className="text-xs text-slate-500">
                                    {label}
                                </div>
                                <div className="text-lg font-semibold text-slate-800">
                                    {value}
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>
                <p className="text-xs text-slate-500">
                    Last successful discovery: {stats.last_run ?? 'never'}
                </p>

                <Card className="shadow-sm">
                    <CardHeader className="border-b border-slate-100">
                        <CardTitle className="text-sm font-semibold text-slate-700">
                            Discover now
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-wrap items-center gap-2 pt-3">
                        <select
                            aria-label="Kind"
                            value={type}
                            onChange={(e) => {
                                setType(e.target.value);
                                setId('');
                            }}
                            className="rounded-lg border border-slate-200 p-2 text-sm"
                        >
                            {Object.keys(subjects).map((key) => (
                                <option key={key} value={key}>
                                    {key}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label="Which one"
                            value={id}
                            onChange={(e) => setId(e.target.value)}
                            className="rounded-lg border border-slate-200 p-2 text-sm"
                        >
                            <option value="">Choose…</option>
                            {(subjects[type] ?? []).map((subject) => (
                                <option key={subject.id} value={subject.id}>
                                    {subject.name}
                                </option>
                            ))}
                        </select>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={id === '' || !stats.enabled}
                            onClick={() =>
                                router.post(
                                    `${BASE}/enrich`,
                                    { type, id },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Queue discovery
                        </Button>
                        <Button
                            type="button"
                            disabled={!stats.enabled}
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `${BASE}/learn`,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Suggest from customer spellings
                        </Button>
                    </CardContent>
                </Card>

                {errors.context_words && (
                    <p className="text-sm text-red-600">
                        {errors.context_words}
                    </p>
                )}

                <Card className="shadow-sm">
                    <CardHeader className="border-b border-slate-100">
                        <CardTitle className="text-sm font-semibold text-slate-700">
                            Words
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3 pt-3">
                        <div className="flex flex-wrap gap-2">
                            <select
                                aria-label="Status"
                                value={filters.status}
                                onChange={(e) => show(e.target.value, q)}
                                className="rounded-lg border border-slate-200 p-2 text-sm"
                            >
                                {STATUSES.map((status) => (
                                    <option key={status} value={status}>
                                        {status === '' ? 'All' : status}
                                    </option>
                                ))}
                            </select>
                            <input
                                aria-label="Search words"
                                maxLength={60}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                onKeyDown={(e) =>
                                    e.key === 'Enter' && show(filters.status, q)
                                }
                                className="rounded-lg border border-slate-200 p-2 text-sm"
                            />
                        </div>
                        {terms.data.length === 0 && (
                            <p className="text-sm text-slate-500">
                                Nothing here yet.
                            </p>
                        )}
                        <ul className="divide-y divide-slate-100">
                            {terms.data.map((term) => (
                                <li
                                    key={term.id}
                                    className="space-y-1 py-3 text-sm"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <span className="font-medium text-slate-800">
                                                {term.term}
                                            </span>
                                            <span className="text-slate-500">
                                                {' '}
                                                means{' '}
                                            </span>
                                            <span className="font-medium text-slate-800">
                                                {term.canonical}
                                            </span>
                                            <span className="ml-2 rounded bg-slate-100 px-2 py-0.5 text-xs">
                                                {term.status}
                                            </span>
                                        </div>
                                        <div className="flex gap-2">
                                            {term.status !== 'active' && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        decide(
                                                            term,
                                                            term.status ===
                                                                'pending'
                                                                ? 'approve'
                                                                : 'activate',
                                                        )
                                                    }
                                                >
                                                    {term.status === 'pending'
                                                        ? 'Approve'
                                                        : 'Activate'}
                                                </Button>
                                            )}
                                            {term.status === 'active' && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        decide(
                                                            term,
                                                            'deactivate',
                                                        )
                                                    }
                                                >
                                                    Switch off
                                                </Button>
                                            )}
                                            {term.status !== 'rejected' && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        decide(term, 'reject')
                                                    }
                                                >
                                                    Reject
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                    <p className="text-xs text-slate-500">
                                        {LANGUAGES[term.language] ??
                                            term.language}{' '}
                                        · {term.type.replace(/_/g, ' ')}
                                        {term.category
                                            ? ` · ${term.category}`
                                            : ''}{' '}
                                        · confidence{' '}
                                        {Math.round(term.confidence * 100)}% ·
                                        source {term.source}
                                        {term.license
                                            ? ` (${term.license})`
                                            : ''}
                                        {term.verified
                                            ? ` · checked ${term.verified}`
                                            : ''}
                                    </p>
                                    {term.source_ref?.startsWith(
                                        'https://',
                                    ) && (
                                        <a
                                            href={term.source_ref}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="text-xs text-brand underline"
                                        >
                                            View source
                                        </a>
                                    )}
                                    {term.status !== 'active' && (
                                        <label className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                                            Use only when the message also says
                                            (optional, comma separated):
                                            <input
                                                aria-label={`Context words for ${term.term}`}
                                                maxLength={120}
                                                value={
                                                    context[term.id] ??
                                                    term.context_words.join(
                                                        ', ',
                                                    )
                                                }
                                                onChange={(e) =>
                                                    setContext({
                                                        ...context,
                                                        [term.id]:
                                                            e.target.value,
                                                    })
                                                }
                                                className="rounded border border-slate-200 p-1 text-sm"
                                            />
                                        </label>
                                    )}
                                    {term.status === 'active' &&
                                        term.context_words.length > 0 && (
                                            <p className="text-xs text-slate-600">
                                                Only when the message also says:{' '}
                                                {term.context_words.join(', ')}
                                            </p>
                                        )}
                                    {term.reason && (
                                        <p className="text-xs text-slate-600">
                                            {term.reason}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap gap-1">
                            {terms.links
                                .filter((link) => link.url !== null)
                                .map((link) => (
                                    <Link
                                        key={link.label}
                                        href={link.url as string}
                                        preserveScroll
                                        className={`rounded px-2 py-1 text-xs ${link.active ? 'bg-slate-200' : 'text-brand'}`}
                                        dangerouslySetInnerHTML={{
                                            __html: link.label,
                                        }}
                                    />
                                ))}
                        </div>
                    </CardContent>
                </Card>

                <Card className="shadow-sm">
                    <CardHeader className="border-b border-slate-100">
                        <CardTitle className="text-sm font-semibold text-slate-700">
                            Failed discovery runs
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="pt-3">
                        {failures.length === 0 ? (
                            <p className="text-sm text-slate-500">
                                No failures.
                            </p>
                        ) : (
                            <ul className="space-y-2 text-sm text-slate-700">
                                {failures.map((run) => (
                                    <li key={run.id}>
                                        {run.subject_type} #{run.subject_id} ·{' '}
                                        {run.attempts} attempt(s) ·{' '}
                                        {run.created_at}
                                        <div className="text-xs text-slate-500">
                                            {run.error}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}
