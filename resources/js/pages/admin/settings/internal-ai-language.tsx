import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { getXsrfToken } from '@/lib/csrf';

type Texts = { en: string; bn: string; bl: string };

type Preview = {
    language: string | null;
    intent: string | null;
    confidence: number;
    act: string;
    understood_as: string;
    corrected: Record<string, string>;
    reply: string;
};

const LANGUAGES: Record<string, string> = {
    en: 'English',
    bn: 'Bengali',
    bl: 'Banglish',
};

type Props = {
    synonyms: string;
    corrections: string;
    examples: string;
    replies: Record<string, Texts>;
    replyLabels: Record<string, string>;
    intents: Record<string, string>;
    unknown: {
        id: string;
        message: string;
        language: string;
        reason: string;
        count: number;
        last: string;
        suspected_intent: string | null;
        confidence: number;
        understood_as: string | null;
    }[];
};

const BASE = '/admin/settings/ai-assistant';

const AREA =
    'w-full rounded-lg border border-slate-200 p-3 text-sm focus:ring-1 focus:ring-brand focus:outline-none';

const REASONS: Record<string, string> = {
    not_understood: 'Not understood',
    product_not_found: 'Product not found',
    low_confidence: 'Unsure',
    off_topic: 'Off topic',
};

const LISTS = [
    {
        key: 'synonyms',
        title: 'Synonyms and local words',
        help: 'One per line: customer word = usual word. Example: timepiece = watch',
    },
    {
        key: 'corrections',
        title: 'Common spelling mistakes',
        help: 'One per line: wrong spelling = correct spelling. Example: wach = watch',
    },
    {
        key: 'examples',
        title: 'Example phrases',
        help: 'One per line: phrase = meaning code (listed below).',
    },
] as const;

export default function InternalAiLanguage(props: Props) {
    const { data, setData, post, processing, errors } = useForm({
        synonyms: props.synonyms,
        corrections: props.corrections,
        examples: props.examples,
        replies: props.replies,
    });
    const [message, setMessage] = useState('');
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [previewing, setPreviewing] = useState(false);

    // Tries a message against the wording above, which is not saved yet.
    const runPreview = async (text: string) => {
        setPreviewing(true);
        setPreviewError(null);

        try {
            const response = await fetch(`${BASE}/language/preview`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    message: text,
                    synonyms: data.synonyms,
                    corrections: data.corrections,
                    examples: data.examples,
                }),
            });
            const json = await response.json();

            if (!response.ok) {
                setPreview(null);
                setPreviewError(
                    Object.values(json.errors ?? {})
                        .flat()
                        .join(' ') ||
                        json.message ||
                        'Could not preview.',
                );

                return;
            }

            setPreview(json as Preview);
        } catch {
            setPreview(null);
            setPreviewError('Could not preview.');
        } finally {
            setPreviewing(false);
        }
    };

    return (
        <>
            <Head title="Internal AI language" />
            <div className="max-w-3xl space-y-4">
                <Link
                    href={BASE}
                    className="text-sm text-slate-600 underline underline-offset-2"
                >
                    Back to AI Assistant settings
                </Link>

                <Card className="shadow-sm">
                    <CardHeader className="border-b border-slate-100">
                        <CardTitle className="text-sm font-semibold text-slate-700">
                            Messages it could not answer
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3 pt-3">
                        <p className="text-xs text-slate-600">
                            Kept for 30 days, without contact details or order
                            numbers. Nothing here changes how the assistant
                            behaves until you add wording below.
                        </p>
                        {props.unknown.length === 0 ? (
                            <p className="text-sm text-slate-600">
                                Nothing to review.
                            </p>
                        ) : (
                            <>
                                <ul className="max-h-80 divide-y divide-slate-100 overflow-y-auto text-sm">
                                    {props.unknown.map((entry) => (
                                        <li key={entry.id} className="py-2">
                                            <p className="break-words text-slate-800">
                                                {entry.message}
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {REASONS[entry.reason] ??
                                                    entry.reason}{' '}
                                                ·{' '}
                                                {LANGUAGES[entry.language] ??
                                                    entry.language}{' '}
                                                · {entry.count}× · {entry.last}
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                Suspected meaning:{' '}
                                                {entry.suspected_intent
                                                    ? `${props.intents[entry.suspected_intent] ?? entry.suspected_intent} (${Math.round(entry.confidence * 100)}%)`
                                                    : 'none'}
                                                {entry.understood_as
                                                    ? ` · read as "${entry.understood_as}"`
                                                    : ''}
                                            </p>
                                            <div className="mt-1 flex gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        setMessage(
                                                            entry.message,
                                                        );
                                                        runPreview(
                                                            entry.message,
                                                        );
                                                    }}
                                                >
                                                    Preview
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setData(
                                                            'examples',
                                                            `${data.examples}${data.examples === '' ? '' : '\n'}${entry.message} = `,
                                                        )
                                                    }
                                                >
                                                    Add as example phrase
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.post(
                                                            `${BASE}/language/unknown/${entry.id}/dismiss`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Reject
                                                </Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            `${BASE}/language/clear-unknown`,
                                        )
                                    }
                                >
                                    Clear list
                                </Button>
                            </>
                        )}
                    </CardContent>
                </Card>

                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        post(`${BASE}/language`, { preserveScroll: true });
                    }}
                >
                    <Card className="shadow-sm">
                        <CardContent className="space-y-4 pt-4">
                            {LISTS.map((list) => (
                                <div key={list.key} className="space-y-1">
                                    <label
                                        htmlFor={list.key}
                                        className="text-sm font-medium text-slate-700"
                                    >
                                        {list.title}
                                    </label>
                                    <p className="text-xs text-slate-600">
                                        {list.help}
                                    </p>
                                    <textarea
                                        id={list.key}
                                        rows={5}
                                        maxLength={10000}
                                        className={AREA}
                                        value={data[list.key]}
                                        onChange={(e) =>
                                            setData(list.key, e.target.value)
                                        }
                                    />
                                    {errors[list.key] && (
                                        <p className="text-xs text-red-600">
                                            {errors[list.key]}
                                        </p>
                                    )}
                                </div>
                            ))}
                            <p className="text-xs text-slate-600">
                                Meaning codes:{' '}
                                {Object.entries(props.intents)
                                    .map(
                                        ([code, label]) => `${code} (${label})`,
                                    )
                                    .join(', ')}
                            </p>
                        </CardContent>
                    </Card>

                    <Card className="shadow-sm">
                        <CardHeader className="border-b border-slate-100">
                            <CardTitle className="text-sm font-semibold text-slate-700">
                                Preview before you save
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3 pt-3">
                            <p className="text-xs text-slate-600">
                                Type a customer message to see what the
                                assistant would understand and reply, using the
                                wording above. Nothing is saved and nothing is
                                logged.
                            </p>
                            <div className="flex gap-2">
                                <input
                                    aria-label="Customer message to preview"
                                    maxLength={200}
                                    value={message}
                                    onChange={(e) => setMessage(e.target.value)}
                                    className={AREA}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={previewing || message.length < 2}
                                    onClick={() => runPreview(message)}
                                >
                                    Preview
                                </Button>
                            </div>
                            {previewError && (
                                <p className="text-xs text-red-600">
                                    {previewError}
                                </p>
                            )}
                            {preview && (
                                <div className="space-y-1 rounded-lg bg-slate-50 p-3 text-sm">
                                    <p className="text-xs text-slate-600">
                                        Language:{' '}
                                        {preview.language
                                            ? LANGUAGES[preview.language]
                                            : 'not clear'}{' '}
                                        · Meaning:{' '}
                                        {preview.intent
                                            ? (props.intents[preview.intent] ??
                                              preview.intent)
                                            : 'none'}{' '}
                                        ({Math.round(preview.confidence * 100)}
                                        %) · Type: {preview.act}
                                    </p>
                                    <p className="text-xs text-slate-600">
                                        Read as: &quot;{preview.understood_as}
                                        &quot;
                                    </p>
                                    <p className="break-words whitespace-pre-line text-slate-800">
                                        {preview.reply}
                                    </p>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="shadow-sm">
                        <CardHeader className="border-b border-slate-100">
                            <CardTitle className="text-sm font-semibold text-slate-700">
                                Your own replies (leave blank for the standard
                                one)
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4 pt-3">
                            {Object.entries(props.replyLabels).map(
                                ([key, label]) => (
                                    <div key={key} className="space-y-1">
                                        <p className="text-sm font-medium text-slate-700">
                                            {label}
                                        </p>
                                        {(['en', 'bn', 'bl'] as const).map(
                                            (lang) => (
                                                <textarea
                                                    key={lang}
                                                    rows={2}
                                                    maxLength={500}
                                                    aria-label={`${label} (${LANGUAGES[lang]})`}
                                                    placeholder={
                                                        lang === 'en'
                                                            ? 'English'
                                                            : lang === 'bn'
                                                              ? 'বাংলা'
                                                              : 'Banglish'
                                                    }
                                                    className={AREA}
                                                    value={
                                                        data.replies[key][lang]
                                                    }
                                                    onChange={(e) =>
                                                        setData('replies', {
                                                            ...data.replies,
                                                            [key]: {
                                                                ...data.replies[
                                                                    key
                                                                ],
                                                                [lang]: e.target
                                                                    .value,
                                                            },
                                                        })
                                                    }
                                                />
                                            ),
                                        )}
                                    </div>
                                ),
                            )}
                        </CardContent>
                    </Card>

                    <p className="text-xs text-slate-600">
                        Saving approves everything above. Nothing the assistant
                        hears from customers is added by itself.
                    </p>
                    <Button type="submit" disabled={processing}>
                        Approve and save
                    </Button>
                </form>
            </div>
        </>
    );
}
