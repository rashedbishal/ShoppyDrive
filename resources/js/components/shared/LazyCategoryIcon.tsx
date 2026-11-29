import { ShoppingBag } from 'lucide-react';
import { lazy, Suspense } from 'react';
import type { JSX } from 'react';

// PERF-003: storefront pages paint first and fetch the icons afterwards. The
// bag is what the icon falls back to.
// PERF-ICONS: a small curated icon set, not the full Lucide registry (which
// it still loads for any icon outside that set).
const CategoryIcon = lazy(() =>
    import('@/lib/storefront-category-icons').then((module) => ({
        default: module.CategoryIcon,
    })),
);

type LazyCategoryIconProps = {
    icon?: string | null;
    className?: string;
};

export function LazyCategoryIcon({
    icon,
    className,
}: LazyCategoryIconProps): JSX.Element {
    return (
        <Suspense
            fallback={<ShoppingBag className={className} strokeWidth={1.75} />}
        >
            <CategoryIcon icon={icon} className={className} />
        </Suspense>
    );
}
