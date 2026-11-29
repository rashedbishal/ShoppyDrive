import { router } from '@inertiajs/react';
import { LogOut, Package, UserCircle2, UserCog } from 'lucide-react';
import { AccountTriggerButton } from '@/components/layout/header-menu-triggers';
import type { AccountTriggerUser } from '@/components/layout/header-menu-triggers';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

type HeaderAccountMenuProps = {
    user: AccountTriggerUser & { email: string };
    /** Open straight away: the shopper clicked the button before this loaded. */
    defaultOpen?: boolean;
    onLogout: () => void;
};

/**
 * PERF-JS: the header's account menu, loaded after the first paint
 * (lib/deferred-ui). Same items and behaviour as before it moved here.
 */
export default function HeaderAccountMenu({
    user,
    defaultOpen = false,
    onLogout,
}: HeaderAccountMenuProps): React.JSX.Element {
    return (
        <DropdownMenu modal={false} defaultOpen={defaultOpen}>
            <DropdownMenuTrigger asChild>
                <AccountTriggerButton user={user} />
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                className="w-56 rounded-2xl p-2 shadow-[var(--shadow-dropdown)]"
            >
                <DropdownMenuLabel className="px-3 py-2">
                    <p className="text-sm font-semibold text-[var(--color-text-primary)]">
                        {user.name}
                    </p>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                        {user.email}
                    </p>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    onSelect={(e) => {
                        e.preventDefault();
                        router.get('/account');
                    }}
                    className="cursor-pointer rounded-xl px-3 py-2.5"
                >
                    <UserCircle2 className="size-4" />
                    My account
                </DropdownMenuItem>
                <DropdownMenuItem
                    onSelect={(e) => {
                        e.preventDefault();
                        router.get('/account/orders');
                    }}
                    className="cursor-pointer rounded-xl px-3 py-2.5"
                >
                    <Package className="size-4" />
                    My orders
                </DropdownMenuItem>
                <DropdownMenuItem
                    onSelect={(e) => {
                        e.preventDefault();
                        router.get('/account/profile');
                    }}
                    className="cursor-pointer rounded-xl px-3 py-2.5"
                >
                    <UserCog className="size-4" />
                    Profile &amp; settings
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    onSelect={(e) => {
                        e.preventDefault();
                        onLogout();
                    }}
                    className="cursor-pointer rounded-xl px-3 py-2.5 text-[var(--color-primary)]"
                >
                    <LogOut className="size-4" />
                    Log out
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
