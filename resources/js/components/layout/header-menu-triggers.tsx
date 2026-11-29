import { Palette } from 'lucide-react';
import type { ComponentProps } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';

/**
 * PERF-JS: the header's menu buttons, kept apart from the Radix dropdowns so
 * the header can draw them at once while the dropdown code loads later
 * (lib/deferred-ui). The lazy menus render these same buttons as their
 * triggers, so nothing moves or changes when they take over.
 */
export function ThemeTriggerButton(
    props: ComponentProps<'button'>,
): React.JSX.Element {
    return (
        <button
            type="button"
            aria-label="Change theme"
            className="inline-flex size-10 items-center justify-center rounded-xl text-[var(--color-text-secondary)] transition hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-text-primary)]"
            {...props}
        >
            <Palette className="size-5" />
        </button>
    );
}

export type AccountTriggerUser = {
    name: string;
    avatar?: string | null;
};

export function AccountTriggerButton({
    user,
    ...props
}: ComponentProps<'button'> & {
    user: AccountTriggerUser;
}): React.JSX.Element {
    const getInitials = useInitials();

    return (
        <button
            type="button"
            className="ml-1 flex items-center gap-2.5 rounded-2xl border border-[var(--color-border)] bg-white px-2.5 py-1.5 transition hover:border-[var(--color-primary)] hover:shadow-sm"
            {...props}
        >
            <Avatar className="size-8">
                <AvatarImage src={user.avatar ?? undefined} alt={user.name} />
                <AvatarFallback className="bg-[var(--color-secondary)] text-[11px] text-white">
                    {getInitials(user.name)}
                </AvatarFallback>
            </Avatar>
            <span className="hidden max-w-[120px] flex-col text-left leading-none md:flex">
                <span className="truncate text-[13px] font-semibold text-[var(--color-text-primary)]">
                    {user.name}
                </span>
                <span className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
                    My account
                </span>
            </span>
        </button>
    );
}
