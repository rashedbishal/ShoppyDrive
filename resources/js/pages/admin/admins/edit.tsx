import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Shield, Smartphone } from 'lucide-react';
import { PermissionMatrix } from '@/components/admin/PermissionMatrix';
import PasswordRequirements from '@/components/password-requirements';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { CharCount } from '@/components/ui/char-count';
import { RouteModal } from '@/components/ui/route-modal';
import {
    email as emailRule,
    maxLength,
    required,
    validate,
} from '@/lib/validate';

type AdminUser = {
    id: number;
    name: string;
    email: string;
    is_mother: boolean;
    permissions: Record<string, string[]> | null;
};

type SectionGroup = {
    group: string;
    sections: { key: string; label: string; abilities: string[] }[];
};

type CurrentAdmin = {
    id: number;
    is_mother: boolean;
};

/** DISC-109: one phone signed in to the CMS app as this admin. */
type AppLogin = {
    id: number;
    device: string;
    last_used: string | null;
    signed_in: string | null;
};

type Props = {
    adminUser: AdminUser;
    sectionCatalog: SectionGroup[];
    appLogins: AppLogin[];
};

export default function AdminEdit({
    adminUser,
    sectionCatalog,
    appLogins,
}: Props) {
    const { props } = usePage<any>();
    const currentAdmin = props.auth.admin as CurrentAdmin;
    const passwordRequirements = props.password_requirements as string[];
    // Mirrors AdminController's own rule: only the mother admin can grant
    // permissions, and never the mother's own (she always has full access).
    const canManagePermissions = currentAdmin.is_mother && !adminUser.is_mother;
    // SEC-010: changing your own password requires re-entering it, same as
    // the customer-facing settings page. Resetting a *different* admin's
    // password (the mother's privileged action) doesn't need it.
    const isSelfEdit = currentAdmin.id === adminUser.id;

    const { data, setData, put, processing, errors, setError, clearErrors } =
        useForm({
            name: adminUser.name,
            email: adminUser.email,
            current_password: '',
            password: '',
            password_confirmation: '',
            permissions:
                adminUser.permissions ?? ({} as Record<string, string[]>),
        });

    const inputClass =
        'h-9 w-full rounded-lg border border-slate-200 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-brand';

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        clearErrors();
        // The password's actual strength rule is environment-dependent
        // (App\Support\PasswordPolicy) and includes a server-only breach
        // check — nothing to check client-side beyond "was one typed",
        // left to the server's real error instead of a client guess that
        // could pass a password the server then rejects.
        const clientErrors: Record<string, string> = validate(data, {
            name: [required(), maxLength(100)],
            email: [required(), maxLength(150), emailRule()],
        });

        if (data.password && data.password !== data.password_confirmation) {
            clientErrors.password_confirmation = 'The passwords do not match.';
        }

        if (isSelfEdit && data.password && !data.current_password) {
            clientErrors.current_password =
                'Enter your current password to set a new one.';
        }

        if (Object.keys(clientErrors).length > 0) {
            setError(clientErrors);

            return;
        }

        put(route('admin.admins.update', adminUser.id));
    };

    return (
        <>
            <Head title={`Edit ${adminUser.name} — Admin`} />
            <RouteModal
                title="Edit Admin"
                description={adminUser.email}
                returnTo={route('admin.admins.index')}
                className={
                    canManagePermissions ? 'sm:max-w-2xl' : 'sm:max-w-lg'
                }
            >
                {adminUser.is_mother && (
                    <span className="mb-4 flex w-fit items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold tracking-wide text-amber-700 uppercase">
                        <Shield className="size-3" />
                        Mother Admin
                    </span>
                )}

                <form onSubmit={handleSubmit} className="space-y-4">
                    <Card className="shadow-sm">
                        <CardHeader className="border-b border-slate-100">
                            <CardTitle className="text-sm font-semibold text-slate-700">
                                Account Details
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4 pt-3">
                            <div className="grid grid-cols-2 gap-4">
                                <div>
                                    <label className="mb-1 block text-sm font-medium text-slate-700">
                                        Full Name
                                    </label>
                                    <input
                                        maxLength={100}
                                        className={inputClass}
                                        value={data.name}
                                        onChange={(e) =>
                                            setData('name', e.target.value)
                                        }
                                    />
                                    <CharCount
                                        value={data.name}
                                        max={100}
                                        className="mt-1 block text-right"
                                    />
                                    {errors.name && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.name}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1 block text-sm font-medium text-slate-700">
                                        Email Address
                                    </label>
                                    <input
                                        maxLength={150}
                                        type="email"
                                        className={inputClass}
                                        value={data.email}
                                        onChange={(e) =>
                                            setData('email', e.target.value)
                                        }
                                    />
                                    <CharCount
                                        value={data.email}
                                        max={150}
                                        className="mt-1 block text-right"
                                    />
                                    {errors.email && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.email}
                                        </p>
                                    )}
                                </div>
                            </div>

                            {isSelfEdit && (
                                <div>
                                    <label className="mb-1 block text-sm font-medium text-slate-700">
                                        Current Password
                                    </label>
                                    <input
                                        maxLength={255}
                                        type="password"
                                        className={inputClass}
                                        value={data.current_password}
                                        autoComplete="current-password"
                                        onChange={(e) =>
                                            setData(
                                                'current_password',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Required to set a new password"
                                    />
                                    {errors.current_password && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.current_password}
                                        </p>
                                    )}
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-4">
                                <div>
                                    <label className="mb-1 block text-sm font-medium text-slate-700">
                                        New Password
                                    </label>
                                    <input
                                        maxLength={255}
                                        type="password"
                                        className={inputClass}
                                        value={data.password}
                                        onChange={(e) =>
                                            setData('password', e.target.value)
                                        }
                                        placeholder="Leave blank to keep"
                                    />
                                    <div className="mt-1">
                                        <PasswordRequirements
                                            requirements={passwordRequirements}
                                        />
                                    </div>
                                    {errors.password && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.password}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1 block text-sm font-medium text-slate-700">
                                        Confirm Password
                                    </label>
                                    <input
                                        maxLength={255}
                                        type="password"
                                        className={inputClass}
                                        value={data.password_confirmation}
                                        onChange={(e) =>
                                            setData(
                                                'password_confirmation',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Repeat password"
                                    />
                                    {errors.password_confirmation && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.password_confirmation}
                                        </p>
                                    )}
                                </div>
                            </div>
                        </CardContent>
                    </Card>

                    {canManagePermissions && (
                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Permissions
                                </CardTitle>
                                <p className="text-xs text-slate-600">
                                    Pick which sections this admin can see. Each
                                    one defaults to view-only — check Create,
                                    Update or Delete to grant more.
                                </p>
                            </CardHeader>
                            <CardContent className="pt-3">
                                <PermissionMatrix
                                    catalog={sectionCatalog}
                                    value={data.permissions}
                                    onChange={(value) =>
                                        setData('permissions', value)
                                    }
                                />
                            </CardContent>
                        </Card>
                    )}

                    <div className="flex gap-2 pt-2">
                        <Button
                            type="submit"
                            disabled={processing}
                            className="bg-brand text-brand-foreground hover:bg-brand-hover"
                        >
                            {processing ? 'Saving…' : 'Save Changes'}
                        </Button>
                        <Link href={route('admin.admins.index')}>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </Link>
                    </div>
                </form>

                <Card className="mt-4 shadow-sm">
                    <CardHeader className="border-b border-slate-100">
                        <CardTitle className="text-sm font-semibold text-slate-700">
                            CMS App Logins
                        </CardTitle>
                        <p className="text-xs text-slate-600">
                            Phones signed in to the ShoppyDrive CMS app as this
                            admin. Sign out a phone that is lost or no longer
                            used. Changing the password signs out every phone.
                        </p>
                    </CardHeader>
                    <CardContent className="pt-3">
                        {appLogins.length === 0 ? (
                            <p className="text-sm text-slate-600">
                                No phones are signed in to the app.
                            </p>
                        ) : (
                            <ul className="divide-y divide-slate-100">
                                {appLogins.map((login) => (
                                    <li
                                        key={login.id}
                                        className="flex items-center justify-between gap-3 py-2.5"
                                    >
                                        <div className="flex min-w-0 items-center gap-3">
                                            <Smartphone className="size-4 shrink-0 text-slate-500" />
                                            <div className="min-w-0">
                                                <p className="truncate text-sm font-medium text-slate-800">
                                                    {login.device}
                                                </p>
                                                <p className="text-xs text-slate-600">
                                                    {login.last_used
                                                        ? `Last used ${login.last_used}`
                                                        : `Signed in ${login.signed_in ?? ''}`}
                                                </p>
                                            </div>
                                        </div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.delete(
                                                    route(
                                                        'admin.admins.app-logins.destroy',
                                                        {
                                                            admin: adminUser.id,
                                                            token: login.id,
                                                        },
                                                    ),
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Sign out
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </RouteModal>
        </>
    );
}
