<?php

declare(strict_types=1);

use App\Models\HeroSlide;
use App\Models\HomepageSetting;
use App\Models\LandingPage;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ImageOptimizer;
use App\Support\LayoutCache;
use App\Support\PreloadImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Mobile performance remediation (2026-11-29, from the mobile PageSpeed
 * investigation: hero video LCP 4.9 s, eager JS, icon registry, forced
 * reflows). Server behaviour is tested over HTTP; the frontend rules, which
 * PHP cannot run, are pinned by source checks, like the rest of the suite.
 * Real-browser evidence was gathered separately (headless Chrome, local).
 */

beforeEach(function () {
    config(['inertia.ssr.enabled' => false]);
    Storage::fake('public');
});

function mobilePerfSource(string $path): string
{
    return (string) file_get_contents(resource_path($path));
}

function mobilePerfImage(string $directory, int $width, int $height, string $name = 'photo.jpg'): string
{
    return '/storage/'.app(ImageOptimizer::class)->store(UploadedFile::fake()->image($name, $width, $height), $directory);
}

// ── Hero (LCP) ──────────────────────────────────────────────────────────────

test('a video first slide with a poster still preloads that poster at high priority (the light-mode image uses it)', function () {
    HomepageSetting::updateOrCreate(['section_key' => 'hero_slider'], ['section_name' => 'Hero', 'is_visible' => true, 'sort_order' => 1]);
    $slide = HeroSlide::create(['title' => 'Video', 'image' => '/storage/hero-slides/clip.mp4', 'poster' => mobilePerfImage('hero-slides', 1280, 720), 'is_active' => true, 'sort_order' => 1]);

    preg_match_all('#<link rel="preload" as="image"[^>]*>#', $this->get(route('home'))->assertOk()->getContent(), $preloads);

    expect($preloads[0])->toHaveCount(1)
        ->and($preloads[0][0])->toContain('href="'.$slide->poster.'"')->toContain('fetchpriority="high"');
})->skip(fn () => ! function_exists('imagewebp'), 'GD without WebP');

test('the phone-mode poster image uses the same srcset and sizes as the server preload, so the preloaded copy is the one shown', function () {
    HomepageSetting::updateOrCreate(['section_key' => 'hero_slider'], ['section_name' => 'Hero', 'is_visible' => true, 'sort_order' => 1]);
    $slide = HeroSlide::create(['title' => 'Video', 'image' => '/storage/hero-slides/clip.mp4', 'poster' => mobilePerfImage('hero-slides', 1600, 900), 'is_active' => true, 'sort_order' => 1]);
    $posterSrcset = $slide->fresh()->poster_srcset;

    $response = $this->get(route('home'))->assertOk();
    preg_match('#<link rel="preload" as="image"[^>]*>#', $response->getContent(), $preload);

    // The server preloads the poster with its copies at the hero's sizes...
    expect($posterSrcset)->not->toBeNull()->toContain('-400w.webp 400w')
        ->and(html_entity_decode($preload[0] ?? ''))->toContain('imagesrcset="'.$posterSrcset.'"')
        ->toContain('imagesizes="'.PreloadImage::HERO_SIZES.'"');

    // ...the page receives that same srcset for the slide...
    $response->assertInertia(fn ($page) => $page->where('hero_slides.0.poster_srcset', $posterSrcset));

    // ...and the light-mode <img> renders it with the same sizes (IMAGE_SIZES.fullWidth = HERO_SIZES, pinned in ImagePerformanceTest).
    $home = mobilePerfSource('js/pages/Home.tsx');
    expect($home)->toContain('posterSrcset: s.poster_srcset ?? null,')
        ->toContain('srcSet={activeSlide.posterSrcset ?? undefined}')
        ->toMatch('/sizes=\{\s*activeSlide\.posterSrcset\s*\?\s*IMAGE_SIZES\.fullWidth\s*:\s*undefined\s*\}/')
        ->and(mobilePerfSource('js/lib/image-sizes.ts'))->toMatch('/fullWidth:\s*'.preg_quote("'".PreloadImage::HERO_SIZES."'", '/').'/');
})->skip(fn () => ! function_exists('imagewebp'), 'GD without WebP');

test('light hero media is chosen for small screens, Save-Data and slow connections, and shows a video slide as its poster', function () {
    $media = mobilePerfSource('js/lib/hero-media.ts');

    expect($media)->toContain('if (connection?.saveData) {')
        ->toContain("['slow-2g', '2g', '3g'].includes(connection.effectiveType)")
        ->toContain("window.matchMedia('(max-width: 639px)').matches")
        ->toContain('return light && isVideo && !!slide.poster;');
});

test('the hero shows the poster still in light mode, keeps video elsewhere, and paints its first slide without the fade-in', function () {
    $home = mobilePerfSource('js/pages/Home.tsx');

    expect($home)->toContain('const [lightMedia] = useState(prefersLightHeroMedia);')
        ->toMatch('/showsPosterOnly\(\s*activeSlide,\s*activeIsVideo,\s*lightMedia,?\s*\)/')
        ->toContain('src={activeSlide.poster ?? undefined}')
        ->toMatch("/fetchPriority=\\{\\s*hasChangedSlide \\? 'auto' : 'high'\\s*\\}/")
        // desktop keeps the video with its poster (IMG-F3)
        ->toContain('poster={activeSlide.poster ?? undefined}')
        ->toContain("const textInitial = hasChangedSlide ? 'hidden' : false;")
        ->toContain('initial={textInitial}');
});

test('hero autoplay runs only while on screen, never in light mode when a slide would download a video, and hover pauses for a real mouse only', function () {
    $home = mobilePerfSource('js/pages/Home.tsx');

    expect($home)->toContain('new IntersectionObserver(')
        ->toMatch('/!isInView \|\|\s*!autoplayAllowed/')
        // eligibility uses the same poster rule as the renderer (showsPosterOnly)
        ->toMatch('/!isVideoUrl\(slide\.image\) \|\|\s*showsPosterOnly\(slide, true, true\)/')
        ->toContain('if (document.hidden) {')
        ->and(substr_count($home, 'if (isMousePointer(event)) {'))->toBeGreaterThanOrEqual(2);
});

test('the hero dots no longer animate width (a non-composited animation)', function () {
    expect(mobilePerfSource('js/pages/Home.tsx'))->toContain("'h-1.5 rounded-full transition-colors',")
        ->not->toContain("'h-1.5 rounded-full transition-all',");
});

// ── Critical-path JavaScript ────────────────────────────────────────────────

test('the header draws its theme and account buttons at once and loads the Radix dropdowns later, opening on a first click', function () {
    $header = mobilePerfSource('js/components/layout/Header.tsx');
    $triggers = mobilePerfSource('js/components/layout/header-menu-triggers.tsx');
    $deferred = mobilePerfSource('js/lib/deferred-ui.ts');

    expect($header)->not->toContain("from '@/components/ui/dropdown-menu'")
        ->not->toContain("import ThemeSwitcher from '@/components/layout/ThemeSwitcher'")
        ->toContain('const showThemeMenu = browserIdle || themeMenuRequested;')
        ->toContain('const showAccountMenu = browserIdle || accountMenuRequested;')
        ->toContain('defaultOpen={themeMenuRequested}')
        ->toContain('defaultOpen={accountMenuRequested}')
        ->and($triggers)->not->toContain('dropdown-menu')
        ->and($deferred)->toContain("import('@/components/layout/ThemeSwitcher')")
        ->toContain("import('@/components/layout/HeaderAccountMenu')")
        ->toContain('LazyThemeSwitcher.preload();')
        ->toContain('LazyHeaderAccountMenu.preload();')
        ->and(mobilePerfSource('js/components/layout/HeaderAccountMenu.tsx'))->toContain('<DropdownMenu modal={false} defaultOpen={defaultOpen}>')
        ->and(mobilePerfSource('js/components/layout/ThemeSwitcher.tsx'))->toContain('<DropdownMenu modal={false} defaultOpen={defaultOpen}>');
});

test('the homepage loads bundle cards with their section, not before the first paint', function () {
    $home = mobilePerfSource('js/pages/Home.tsx');

    expect($home)->not->toContain("import { BundleCard } from '@/components/shared/BundleCard';")
        ->toContain("import('@/components/shared/BundleCard')")
        ->toContain('<LazyBundleCard');
});

// ── Category icons ──────────────────────────────────────────────────────────

test('storefront category icons use the curated set, the admin keeps the full registry', function () {
    $curated = mobilePerfSource('js/lib/storefront-category-icons.tsx');

    foreach (['js/components/shared/LazyCategoryIcon.tsx', 'js/components/layout/MegaMenu.tsx', 'js/components/layout/MobileMenu.tsx'] as $storefront) {
        expect(mobilePerfSource($storefront))->toContain("import('@/lib/storefront-category-icons')")
            ->not->toContain("import('@/lib/category-icons')");
    }

    expect($curated)->not->toContain("from 'lucide-react/dynamic'")
        // any other icon still renders, via the full registry loaded only then
        ->toContain("import('@/lib/category-icons')")
        ->and(mobilePerfSource('js/components/ui/icon-picker.tsx'))->toContain("from '@/lib/category-icons'")
        ->and(mobilePerfSource('js/pages/admin/categories/index.tsx'))->toContain("from '@/lib/category-icons'");
});

test('every icon a category uses today, and the default, is in the curated storefront set', function () {
    $curated = mobilePerfSource('js/lib/storefront-category-icons.tsx');

    // The live categories use these five (read-only check, 2026-11-29).
    foreach (['gamepad', 'gift', 'lamp', 'shopping-bag', 'watch'] as $name) {
        expect($curated)->toMatch("/^\\s*'?".preg_quote($name, '/')."'?: [A-Z][A-Za-z0-9]*,$/m");
    }
});

// ── Forced reflow ───────────────────────────────────────────────────────────

test('the auto slider measures once and after resizes, and advances only while on screen', function () {
    $slider = mobilePerfSource('js/components/shared/AutoSlider.tsx');
    $advance = substr($slider, strpos($slider, 'const advance = useCallback('), 600);

    expect($slider)->toContain('new ResizeObserver(')
        ->toContain('new IntersectionObserver(')
        ->toContain('if (paused || reducedMotion || !inView) {')
        ->and($advance)->toContain('measurements.current ?? measure()')
        ->not->toContain('getComputedStyle')
        ->not->toContain('offsetWidth');
});

// ── Images ──────────────────────────────────────────────────────────────────

test('the boot loader draws the logo from a small copy sized to how it is shown', function () {
    $logo = mobilePerfImage('logos', 800, 800, 'logo.png');
    Setting::updateOrCreate(['key' => 'logo'], ['value' => $logo, 'group' => 'general']);
    LayoutCache::forget(LayoutCache::SETTINGS);

    $html = $this->get(route('home'))->assertOk()->getContent();
    preg_match('#<div id="boot-loader".*?<img[^>]*>#s', $html, $img);

    expect($img[0] ?? '')->toContain('src="'.$logo.'"')
        ->toContain('-160w.webp 160w')
        ->toContain('sizes="(max-width: 614px) ')
        ->toContain('fetchpriority="high"');
})->skip(fn () => ! function_exists('imagewebp'), 'GD without WebP');

test('a boot-loader logo without copies keeps its plain src', function () {
    Setting::updateOrCreate(['key' => 'logo'], ['value' => '/images/brand/logo.svg', 'group' => 'general']);
    LayoutCache::forget(LayoutCache::SETTINGS);

    $html = $this->get(route('home'))->assertOk()->getContent();
    preg_match('#<div id="boot-loader".*?<img[^>]*>#s', $html, $img);

    expect($img[0] ?? '')->toContain('src="/images/brand/logo.svg"')->not->toContain('srcset=');
});

test('brand logos carry an intrinsic size for their fixed box', function () {
    expect(mobilePerfSource('js/components/shared/BrandCard.tsx'))->toMatch('/width=\{112\}\s+height=\{112\}/');
});

// ── Product videos (DISC-107) ───────────────────────────────────────────────

/** @return list<string> every <video .../> element in a page's source */
function mobilePerfVideoElements(string $path): array
{
    preg_match_all('#<video\b.*?/>#s', mobilePerfSource($path), $matches);

    return $matches[0];
}

test('product page videos show their thumbnail and download only when played; gallery thumbnails never load the video', function () {
    $videos = mobilePerfVideoElements('js/pages/catalog/ProductDetail.tsx');

    expect($videos)->toHaveCount(2);

    foreach ($videos as $video) {
        expect($video)->toContain('src={currentMedia.path}')
            ->toContain('poster={')->toContain('preload="none"');
    }
});

test('landing page product videos show their thumbnail and download only when played; gallery thumbnails never load the video', function () {
    $galleryVideos = array_values(array_filter(
        mobilePerfVideoElements('js/pages/landing/LandingPage.tsx'),
        fn (string $video): bool => str_contains($video, 'orderedMedia') || str_contains($video, 'item.path'),
    ));

    expect($galleryVideos)->toHaveCount(1)
        ->and($galleryVideos[0])->toContain('poster={')->toContain('preload="none"');
});

test('a landing page sends each video\'s thumbnail with the product media', function () {
    createMotherAdmin();
    $product = Product::factory()->create(['is_active' => true, 'published_at' => now()->subDay(), 'price' => 500, 'stock_quantity' => 10]);
    $product->media()->create(['path' => '/storage/products/clip.mp4', 'poster' => '/storage/products/clip-still.webp', 'type' => 'video', 'is_primary' => false, 'sort_order' => 0]);
    $page = LandingPage::create([
        'title' => 'Promo', 'slug' => 'video-promo', 'product_id' => $product->id, 'is_active' => true,
        'sections' => LandingPage::defaultSections(),
    ]);

    $this->get(route('lp.show', $page->slug))->assertOk()->assertInertia(fn ($inertia) => $inertia
        ->where('product.media.0.type', 'video')
        ->where('product.media.0.poster', '/storage/products/clip-still.webp'));
});
