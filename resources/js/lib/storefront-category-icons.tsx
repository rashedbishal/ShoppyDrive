import {
    Baby,
    Backpack,
    Bike,
    BookOpen,
    Camera,
    Car,
    Dumbbell,
    Flower2,
    Footprints,
    Gamepad,
    Gamepad2,
    Gem,
    Gift,
    Glasses,
    Headphones,
    Heart,
    House,
    Lamp,
    LampDesk,
    Laptop,
    Lightbulb,
    Palette,
    PawPrint,
    Puzzle,
    Shirt,
    ShoppingBag,
    Smartphone,
    Sofa,
    Sparkles,
    ToyBrick,
    Utensils,
    Watch,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { lazy, Suspense } from 'react';

/**
 * PERF-ICONS: the storefront's category icons without the full Lucide
 * registry. `lucide-react/dynamic` (lib/category-icons.tsx) bundles the name
 * and loader of every Lucide icon (about 214 KB before compression), which
 * the homepage, mega menu and mobile menu fetched just to draw a few icons.
 *
 * These are the icons categories use (on 2026-11-29: gamepad, gift, lamp,
 * shopping-bag, watch) plus common shop-category choices. Any other name the
 * admin picks still renders: it falls back to the full registry, loaded only
 * then. The admin icon picker keeps using lib/category-icons.tsx directly.
 */
const CURATED_ICONS: Record<string, LucideIcon> = {
    baby: Baby,
    backpack: Backpack,
    bike: Bike,
    'book-open': BookOpen,
    camera: Camera,
    car: Car,
    dumbbell: Dumbbell,
    'flower-2': Flower2,
    footprints: Footprints,
    gamepad: Gamepad,
    'gamepad-2': Gamepad2,
    gem: Gem,
    gift: Gift,
    glasses: Glasses,
    headphones: Headphones,
    heart: Heart,
    house: House,
    lamp: Lamp,
    'lamp-desk': LampDesk,
    laptop: Laptop,
    lightbulb: Lightbulb,
    palette: Palette,
    'paw-print': PawPrint,
    puzzle: Puzzle,
    shirt: Shirt,
    'shopping-bag': ShoppingBag,
    smartphone: Smartphone,
    sofa: Sofa,
    sparkles: Sparkles,
    'toy-brick': ToyBrick,
    utensils: Utensils,
    watch: Watch,
};

/** Exported for the regression test's source check. */
export const CURATED_CATEGORY_ICON_NAMES = Object.keys(CURATED_ICONS);

const RegistryCategoryIcon = lazy(() =>
    import('@/lib/category-icons').then((module) => ({
        default: module.CategoryIcon,
    })),
);

type CategoryIconProps = {
    icon?: string | null;
    className?: string;
};

export function CategoryIcon({
    icon,
    className,
}: CategoryIconProps): React.JSX.Element {
    // No icon set: the same shopping bag the full registry falls back to.
    if (!icon) {
        return <ShoppingBag className={className} strokeWidth={1.75} />;
    }

    const Curated = CURATED_ICONS[icon];

    if (Curated) {
        return <Curated className={className} strokeWidth={1.75} />;
    }

    // Any other name: the full registry (it validates the name and falls
    // back to the bag itself), shown as the bag while it loads.
    return (
        <Suspense
            fallback={<ShoppingBag className={className} strokeWidth={1.75} />}
        >
            <RegistryCategoryIcon icon={icon} className={className} />
        </Suspense>
    );
}
