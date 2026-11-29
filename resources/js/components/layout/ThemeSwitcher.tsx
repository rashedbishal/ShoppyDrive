import { Check } from 'lucide-react';
import { ThemeTriggerButton } from '@/components/layout/header-menu-triggers';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SITE_THEMES, useSiteTheme } from '@/hooks/use-theme';

/**
 * Lets a visitor pick their own storefront look. Purely client-side — stored in localStorage, no backend involved.
 * PERF-JS: loaded after the first paint (lib/deferred-ui); `defaultOpen` opens it at once when the button was
 * clicked before it loaded.
 */
export default function ThemeSwitcher({
    defaultOpen = false,
}: {
    defaultOpen?: boolean;
}): React.JSX.Element {
    const { theme, setTheme } = useSiteTheme();

    return (
        <DropdownMenu modal={false} defaultOpen={defaultOpen}>
            <DropdownMenuTrigger asChild>
                <ThemeTriggerButton />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-48">
                <DropdownMenuLabel>Theme</DropdownMenuLabel>
                <DropdownMenuSeparator />
                {SITE_THEMES.map((option) => (
                    <DropdownMenuItem
                        key={option.value}
                        onClick={() => setTheme(option.value)}
                        className="flex items-center justify-between"
                    >
                        {option.label}
                        {theme === option.value ? (
                            <Check className="size-4" />
                        ) : null}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
