import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { CharCount } from '@/components/ui/char-count';
import { Checkbox } from '@/components/ui/checkbox';
import { Select } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';

type Props = {
    provider: string;
    internalActions: Record<string, { label: string; help: string }>;
    enabledActions: string[];
    providers: Record<string, string>;
    internalStatus: {
        products: number;
        policies: number;
        contact: boolean;
    };
    maskedKey: string;
    fullKey?: string;
    enabled: boolean;
    hasKey: boolean;
    selectedModel: string;
    selectedModelLabel: string;
    selectedModelUnavailable: boolean;
    availableModels: Record<string, string>;
};

export default function AiAssistantSettings({
    provider,
    internalActions,
    enabledActions,
    providers,
    internalStatus,
    maskedKey,
    fullKey,
    enabled,
    hasKey,
    selectedModel,
    selectedModelLabel,
    selectedModelUnavailable,
    availableModels,
}: Props) {
    const { props } = usePage<any>();
    const flash = props.flash as { success?: string } | undefined;
    const canReveal = fullKey !== undefined;

    const [showKey, setShowKey] = useState(false);

    const { data, setData, post, processing } = useForm({
        api_key: '',
        enabled,
        model: selectedModel,
        provider,
        actions: enabledActions,
    });

    const toggleAction = (key: string, on: boolean) =>
        setData(
            'actions',
            on
                ? [...data.actions.filter((a) => a !== key), key]
                : data.actions.filter((a) => a !== key),
        );

    const isGroq = data.provider === 'groq';

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        post(route('admin.settings.ai-assistant.update'));
    };

    const inputClass =
        'h-9 w-full rounded-lg border border-slate-200 px-3 text-sm font-mono focus:outline-none focus:ring-1 focus:ring-brand bg-slate-50 text-slate-700';

    return (
        <>
            <Head title="AI Assistant Settings — Admin" />
            <div className="space-y-5">
                <h1 className="text-xl font-bold text-slate-900">
                    AI Assistant Settings
                </h1>

                {flash?.success && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-700">
                        {flash.success}
                    </div>
                )}

                {isGroq && selectedModelUnavailable && (
                    <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                        <p className="font-medium">
                            The selected model isn't available right now
                        </p>
                        <p className="mt-1 text-xs text-amber-700">
                            Groq's account no longer reports access to "
                            {selectedModelLabel}" — the assistant will fail on
                            every message until
                            {canReveal
                                ? ' you switch to one of the models below and save.'
                                : ' someone with update access switches the model.'}
                        </p>
                    </div>
                )}

                <form onSubmit={handleSubmit}>
                    <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                        {isGroq ? (
                            <Card className="shadow-sm">
                                <CardHeader className="border-b border-slate-100">
                                    <CardTitle className="text-sm font-semibold text-slate-700">
                                        Groq API Key
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-5 pt-3">
                                    <p className="text-xs text-slate-600">
                                        The API key from console.groq.com.
                                        Shoppers never see this — it's only used
                                        by the server when talking to Groq on
                                        their behalf.
                                    </p>

                                    {canReveal && hasKey && (
                                        <div className="space-y-2">
                                            <label className="text-sm font-medium text-slate-700">
                                                Current Key
                                            </label>
                                            <div className="flex items-center gap-2">
                                                <input
                                                    maxLength={255}
                                                    readOnly
                                                    className={inputClass}
                                                    value={
                                                        showKey && fullKey
                                                            ? fullKey
                                                            : maskedKey
                                                    }
                                                />
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setShowKey((v) => !v)
                                                    }
                                                    className="shrink-0"
                                                >
                                                    {showKey ? 'Hide' : 'Show'}
                                                </Button>
                                            </div>
                                            <p className="text-xs text-slate-600">
                                                Only the last 6 characters are
                                                shown for security.
                                            </p>
                                        </div>
                                    )}

                                    {canReveal ? (
                                        <div className="space-y-2">
                                            <label className="text-sm font-medium text-slate-700">
                                                {hasKey
                                                    ? 'Replace Key'
                                                    : 'Paste Your API Key'}
                                            </label>
                                            <input
                                                maxLength={255}
                                                className={inputClass}
                                                placeholder={
                                                    hasKey
                                                        ? 'Leave blank to keep the current key'
                                                        : 'Paste the key from console.groq.com'
                                                }
                                                value={data.api_key}
                                                onChange={(e) =>
                                                    setData(
                                                        'api_key',
                                                        e.target.value,
                                                    )
                                                }
                                                autoComplete="off"
                                            />
                                            <CharCount
                                                value={data.api_key}
                                                max={255}
                                                className="mt-1 block text-right"
                                            />
                                        </div>
                                    ) : (
                                        <p className="text-xs text-slate-600">
                                            You have view-only access. Ask the
                                            owner for update access to change
                                            this.
                                        </p>
                                    )}
                                </CardContent>
                            </Card>
                        ) : (
                            <Card className="shadow-sm">
                                <CardHeader className="border-b border-slate-100">
                                    <CardTitle className="text-sm font-semibold text-slate-700">
                                        Internal AI status
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 pt-3">
                                    <p className="text-xs text-slate-600">
                                        Runs inside this website: no API key and
                                        no outside AI service. It is a
                                        rule-based assistant, not a language
                                        model. It answers product, order and
                                        policy questions in English and Bengali,
                                        and understands much less free-form
                                        wording than Groq. It only answers
                                        questions unless you tick actions below.
                                    </p>
                                    <Link
                                        href="/admin/settings/ai-assistant/language"
                                        className="inline-block text-sm font-medium text-brand underline underline-offset-2"
                                    >
                                        Review unanswered messages and manage
                                        wording
                                    </Link>
                                    <Link
                                        href="/admin/settings/ai-assistant/vocabulary"
                                        className="ml-4 inline-block text-sm font-medium text-brand underline underline-offset-2"
                                    >
                                        Vocabulary discovery
                                    </Link>
                                    <ul className="space-y-1 text-sm text-slate-700">
                                        <li>
                                            Products it can find:{' '}
                                            {internalStatus.products}
                                        </li>
                                        <li>
                                            Published policy pages:{' '}
                                            {internalStatus.policies} of 6
                                        </li>
                                        <li>
                                            WhatsApp or Messenger contact:{' '}
                                            {internalStatus.contact
                                                ? 'set'
                                                : 'not set'}
                                        </li>
                                    </ul>
                                </CardContent>
                            </Card>
                        )}

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Assistant
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4 pt-3">
                                <div className="space-y-2">
                                    <label className="text-sm font-medium text-slate-700">
                                        Provider
                                    </label>
                                    {canReveal ? (
                                        <Select
                                            value={data.provider}
                                            onValueChange={(value) =>
                                                setData('provider', value)
                                            }
                                            options={Object.entries(
                                                providers,
                                            ).map(([value, label]) => ({
                                                value,
                                                label,
                                            }))}
                                        />
                                    ) : (
                                        <p className="text-sm text-slate-700">
                                            {providers[provider]}
                                        </p>
                                    )}
                                    <p className="text-xs text-slate-600">
                                        Only the selected provider answers
                                        customers. Save to apply.
                                    </p>
                                </div>

                                {canReveal && isGroq && (
                                    <div className="space-y-2">
                                        <label className="text-sm font-medium text-slate-700">
                                            Model
                                        </label>
                                        <Select
                                            value={data.model}
                                            onValueChange={(value) =>
                                                setData('model', value)
                                            }
                                            options={Object.entries(
                                                availableModels,
                                            ).map(([value, label]) => ({
                                                value,
                                                label,
                                            }))}
                                        />
                                        <p className="text-xs text-slate-600">
                                            Only models that support tool
                                            calling (needed for product search
                                            and order lookup) are offered here.
                                        </p>
                                    </div>
                                )}

                                {!isGroq && (
                                    <div className="space-y-2 rounded-lg border border-slate-200 p-3">
                                        <p className="text-sm font-medium text-slate-700">
                                            Actions the Internal AI may carry
                                            out
                                        </p>
                                        <p className="text-xs text-slate-600">
                                            Nothing ticked means read-only. Each
                                            action asks the customer to confirm
                                            first. Untick everything and save to
                                            switch all of them off at once.
                                        </p>
                                        {Object.entries(internalActions).map(
                                            ([key, action]) => (
                                                <label
                                                    key={key}
                                                    className="flex items-start gap-2"
                                                >
                                                    <Checkbox
                                                        checked={data.actions.includes(
                                                            key,
                                                        )}
                                                        disabled={!canReveal}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            toggleAction(
                                                                key,
                                                                checked ===
                                                                    true,
                                                            )
                                                        }
                                                        className="mt-0.5"
                                                    />
                                                    <span>
                                                        <span className="block text-sm text-slate-700">
                                                            {action.label}
                                                        </span>
                                                        <span className="block text-xs text-slate-600">
                                                            {action.help}
                                                        </span>
                                                    </span>
                                                </label>
                                            ),
                                        )}
                                    </div>
                                )}

                                <div className="flex items-center justify-between">
                                    <div>
                                        <p className="text-sm font-medium text-slate-700">
                                            Show the assistant on the storefront
                                        </p>
                                        <p className="text-xs text-slate-600">
                                            Adds a third button to the WhatsApp
                                            / Messenger widget. Turning this off
                                            hides it immediately without losing
                                            the key.
                                        </p>
                                    </div>
                                    {canReveal && (
                                        <Switch
                                            checked={data.enabled}
                                            onCheckedChange={(checked) =>
                                                setData('enabled', checked)
                                            }
                                        />
                                    )}
                                </div>

                                {canReveal && (
                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="bg-brand text-brand-foreground hover:bg-brand-hover"
                                    >
                                        Save
                                    </Button>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </form>
            </div>
        </>
    );
}
