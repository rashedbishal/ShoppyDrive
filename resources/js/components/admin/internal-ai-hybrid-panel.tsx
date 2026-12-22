import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

type Counters = Record<string, number>;

export type HybridProps = {
    settings: Record<string, number | boolean>;
    bounds: Record<string, [number, number]>;
    today: Counters;
    week: Counters & { local_percent: number | null };
    total: Counters;
    success_rate: number | null;
    observations: Record<string, number>;
    recent: {
        id: number;
        phrase: string;
        language: string;
        intent: string;
        category: string | null;
        attribute: string | null;
        interpretation: string | null;
        occurrences: number;
        groq_calls: number;
        status: string;
        status_reason: string | null;
    }[];
};

const LABELS: Record<string, string> = {
    daily_requests: 'Groq requests per day',
    daily_tokens: 'Groq tokens per day',
    max_input_tokens: 'Largest request (tokens)',
    max_output_tokens: 'Largest answer (tokens)',
    timeout_seconds: 'Timeout (seconds)',
    retries: 'Retries',
    cooldown_seconds: 'Seconds between calls per visitor',
    duplicate_window_minutes: 'Remember an unresolved message (minutes)',
    min_confidence: 'Smallest confidence Groq may report',
    promote_min_occurrences: 'Sightings before a pattern is permanent',
    promote_min_days: 'Separate days before a pattern is permanent',
    provisional_days: 'Days a new pattern is on trial',
};

export default function InternalAiHybridPanel({
    hybrid,
}: {
    hybrid: HybridProps;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [form, setForm] = useState<Record<string, number | boolean>>({
        ...hybrid.settings,
    });
    const tokens = hybrid.total.tokens_in + hybrid.total.tokens_out;

    return (
        <Card className="shadow-sm">
            <CardHeader className="border-b border-slate-100">
                <CardTitle className="text-sm font-semibold text-slate-700">
                    Groq fallback and learned patterns
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4 pt-3 text-sm text-slate-700">
                <p>
                    Groq is asked only to explain a message the Internal AI
                    could not read, one small request at a time. It never
                    answers the customer and never acts. What it explains is
                    checked against your catalogue and kept as a pattern, so the
                    same question is answered locally next time.
                </p>

                <div className="grid grid-cols-2 gap-3 md:grid-cols-6">
                    {[
                        [
                            'Answered locally (7 days)',
                            hybrid.week.local_percent === null
                                ? '—'
                                : `${hybrid.week.local_percent}%`,
                        ],
                        ['Groq calls today', hybrid.today.fallback_calls],
                        ['Groq calls in total', hybrid.total.fallback_calls],
                        ['Tokens used in total', tokens],
                        [
                            'Groq answers usable',
                            hybrid.success_rate === null
                                ? '—'
                                : `${hybrid.success_rate}%`,
                        ],
                        ['Patterns reused', hybrid.total.learned_reused],
                        ['Patterns learned', hybrid.total.learned_created],
                        ['On trial', hybrid.observations.provisional],
                        ['Permanent', hybrid.observations.active],
                        ['Waiting for review', hybrid.observations.pending],
                        ['Rejected', hybrid.observations.rejected],
                        ['Stopped by budget', hybrid.total.budget_blocked],
                    ].map(([label, value]) => (
                        <div
                            key={label}
                            className="rounded border border-slate-200 p-2"
                        >
                            <div className="text-xs text-slate-500">
                                {label}
                            </div>
                            <div className="text-lg font-semibold">{value}</div>
                        </div>
                    ))}
                </div>

                <div className="space-y-2 rounded border border-slate-200 p-3">
                    <label className="flex items-center gap-2 font-medium">
                        <input
                            type="checkbox"
                            checked={form.enabled === true}
                            onChange={(event) =>
                                setForm({
                                    ...form,
                                    enabled: event.target.checked,
                                })
                            }
                        />
                        Let the Internal AI ask Groq when it cannot understand
                        (uses the Groq key from the AI Assistant settings)
                    </label>
                    <div className="grid gap-2 md:grid-cols-3">
                        {Object.keys(hybrid.bounds).map((key) => (
                            <label key={key} className="text-xs text-slate-600">
                                {LABELS[key] ?? key}
                                <input
                                    type="number"
                                    step={key === 'min_confidence' ? 0.05 : 1}
                                    min={hybrid.bounds[key][0]}
                                    max={hybrid.bounds[key][1]}
                                    value={Number(form[key])}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            [key]: Number(event.target.value),
                                        })
                                    }
                                    className="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-sm"
                                />
                                {errors[key] && (
                                    <span className="text-red-600">
                                        {errors[key]}
                                    </span>
                                )}
                            </label>
                        ))}
                    </div>
                    <Button
                        size="sm"
                        onClick={() =>
                            router.post(
                                '/admin/settings/ai-assistant/vocabulary/hybrid',
                                { ...form, enabled: form.enabled ? 1 : 0 },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Save limits
                    </Button>
                </div>

                <div className="overflow-x-auto">
                    <table className="w-full text-left text-xs">
                        <thead className="text-slate-500">
                            <tr>
                                <th className="p-1">Customer wording</th>
                                <th className="p-1">Read as</th>
                                <th className="p-1">Seen</th>
                                <th className="p-1">Groq calls</th>
                                <th className="p-1">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {hybrid.recent.map((row) => (
                                <tr key={row.id} className="border-t">
                                    <td className="p-1">{row.phrase}</td>
                                    <td className="p-1">
                                        {row.interpretation ?? row.intent}
                                        {row.category && ` · ${row.category}`}
                                    </td>
                                    <td className="p-1">{row.occurrences}</td>
                                    <td className="p-1">{row.groq_calls}</td>
                                    <td className="p-1">
                                        {row.status}
                                        {row.status_reason &&
                                            ` — ${row.status_reason}`}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <p className="mt-1 text-xs text-slate-500">
                        Approve or reject a learned pattern in the word list
                        below (type "learned_pattern").
                    </p>
                </div>
            </CardContent>
        </Card>
    );
}
