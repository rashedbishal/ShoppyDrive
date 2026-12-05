<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Concerns\UpdatesStatusInBulk;
use App\Http\Controllers\Controller;
use App\Models\LandingPage;
use App\Models\Product;
use App\Services\ImageOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Inertia\Inertia;
use Inertia\Response;

class LandingPageController extends Controller
{
    use UpdatesStatusInBulk;

    /**
     * A landing page can promote any product that still exists — active or
     * switched off in the shop, with or without colour/size variants. Only a
     * deleted product is refused.
     */
    private function productExistsRule(): Exists
    {
        return Rule::exists('products', 'id')->whereNull('deleted_at');
    }

    public function index(): Response
    {
        $pages = LandingPage::with([
            'product:id,name',
            'product.images' => fn ($query) => $query->select(['id', 'product_id', 'path', 'is_primary', 'sort_order'])->orderBy('sort_order'),
        ])
            ->latest()
            ->get(['id', 'title', 'slug', 'product_id', 'is_active', 'created_at'])
            ->map(fn (LandingPage $page): array => [
                'id' => $page->id,
                'title' => $page->title,
                'slug' => $page->slug,
                'is_active' => $page->is_active,
                'created_at' => $page->created_at,
                'product' => $page->product === null ? null : [
                    'id' => $page->product->id,
                    'name' => $page->product->name,
                    'image' => $page->product->primaryImagePath(),
                ],
            ]);

        return Inertia::render('admin/landing-pages/index', ['pages' => $pages]);
    }

    public function create(): Response
    {
        $products = Product::orderBy('name')
            ->get(['id', 'name', 'price', 'is_active']);

        return Inertia::render('admin/landing-pages/create', ['products' => $products]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9\-]+$/', 'unique:landing_pages,slug'],
            'product_id' => ['required', 'integer', $this->productExistsRule()],
            'is_active' => ['boolean'],
            'max_order_quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            ...$this->languageRules(),
        ]);

        LandingPage::create([
            'title' => $request->title,
            'slug' => $request->slug,
            'product_id' => $request->product_id,
            'is_active' => $request->boolean('is_active', true),
            'max_order_quantity' => $request->integer('max_order_quantity', 100),
            'sections' => LandingPage::defaultSections(),
            'bangla_enabled' => $request->boolean('bangla_enabled'),
            'default_language' => $request->input('default_language') ?? 'en',
        ]);

        return redirect()->route('admin.landing-pages.index')
            ->with('success', 'Landing page created.');
    }

    public function edit(LandingPage $landingPage): Response
    {
        $products = Product::orderBy('name')
            ->get(['id', 'name', 'price', 'is_active']);

        return Inertia::render('admin/landing-pages/edit', [
            // DISC-65: description too, shown beside its Bangla box.
            'page' => $landingPage->load('product:id,name,price,free_delivery,description'),
            'sections' => $landingPage->getSections(),
            'sectionsBn' => (object) $landingPage->banglaSections(),
            'products' => $products,
            // The page's saved product: its images feed the hero carousel and
            // its variants feed the combo builder.
            'productMedia' => $landingPage->product?->media()->get(['id', 'path', 'type'])->values() ?? [],
            'productVariants' => $landingPage->product?->variants()->get(['id', 'sku', 'price', 'stock_quantity', 'attributes'])->values() ?? [],
        ]);
    }

    public function update(Request $request, LandingPage $landingPage): RedirectResponse
    {
        $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9\-]+$/', Rule::unique('landing_pages', 'slug')->ignore($landingPage->id)],
            'product_id' => ['required', 'integer', $this->productExistsRule()],
            'is_active' => ['boolean'],
            'max_order_quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sections' => ['nullable', 'array'],
            'sections.description.custom_content' => ['nullable', 'string', 'max:20000'],
            ...$this->sectionRules((int) $request->input('product_id')),
            ...$this->languageRules(),
            'title_bn' => ['nullable', 'string', 'max:100'],
            ...$this->banglaSectionRules(),
        ]);

        $landingPage->update([
            'title' => $request->title,
            'slug' => $request->slug,
            'product_id' => $request->product_id,
            'is_active' => $request->boolean('is_active'),
            'max_order_quantity' => $request->integer('max_order_quantity', (int) $landingPage->max_order_quantity),
            'sections' => $request->input('sections', $landingPage->sections),
            // DISC-65: Bangla text is saved whether Bangla is on or off, so
            // turning it off only hides it.
            'bangla_enabled' => $request->boolean('bangla_enabled', (bool) $landingPage->bangla_enabled),
            'default_language' => $request->input('default_language') ?? $landingPage->default_language ?? 'en',
            'title_bn' => $request->input('title_bn', $landingPage->title_bn),
            'sections_bn' => $request->input('sections_bn', $landingPage->sections_bn),
        ]);

        return redirect()->route('admin.landing-pages.index')
            ->with('success', 'Landing page saved.');
    }

    /**
     * Rules for the structured parts of the page builder. Everything else in
     * `sections` stays free-form text, as before.
     *
     * @return array<string, mixed>
     */
    private function sectionRules(int $productId): array
    {
        $variantExists = Rule::exists('product_variants', 'id')->where('product_id', $productId);

        return [
            'sections.hero.badge' => ['nullable', 'string', 'max:40'],
            'sections.hero.headline' => ['nullable', 'string', 'max:120'],
            'sections.hero.subheadline' => ['nullable', 'string', 'max:250'],
            'sections.hero.cta_text' => ['nullable', 'string', 'max:30'],
            'sections.hero.secondary_cta_text' => ['nullable', 'string', 'max:30'],
            'sections.hero.bg_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sections.description.badge' => ['nullable', 'string', 'max:40'],
            'sections.description.title' => ['nullable', 'string', 'max:120'],
            'sections.description.selection_title' => ['nullable', 'string', 'max:60'],
            'sections.description.selection_hint' => ['nullable', 'string', 'max:140'],
            'sections.gallery.title' => ['nullable', 'string', 'max:60'],
            'sections.delivery.title' => ['nullable', 'string', 'max:80'],
            'sections.delivery.text' => ['nullable', 'string', 'max:400'],
            'sections.delivery.cta_text' => ['nullable', 'string', 'max:30'],
            'sections.delivery.contact_label' => ['nullable', 'string', 'max:60'],
            'sections.selection.title' => ['nullable', 'string', 'max:80'],
            'sections.selection.subtitle' => ['nullable', 'string', 'max:160'],
            'sections.selection.notes_label' => ['nullable', 'string', 'max:40'],
            'sections.selection.notes_placeholder' => ['nullable', 'string', 'max:100'],
            'sections.benefits.title' => ['nullable', 'string', 'max:80'],
            'sections.benefits.items' => ['nullable', 'array', 'max:12'],
            'sections.benefits.items.*' => ['nullable', 'string', 'max:100'],
            'sections.testimonials.title' => ['nullable', 'string', 'max:80'],
            'sections.testimonials.mode' => ['nullable', Rule::in(['text', 'image'])],
            'sections.testimonials.images' => ['nullable', 'array', 'max:12'],
            'sections.testimonials.images.*' => ['string', 'max:500', 'regex:#^/storage/landing-testimonials/#'],
            'sections.testimonials.items' => ['nullable', 'array', 'max:12'],
            'sections.testimonials.items.*.name' => ['nullable', 'string', 'max:60'],
            // Rich text: up to 2,000 characters of HTML, but at most 400 characters a visitor can read.
            'sections.testimonials.items.*.text' => ['nullable', 'string', 'max:2000', $this->reviewTextRule()],
            'sections.testimonials.items.*.rating' => ['nullable', 'integer', 'between:1,5'],
            'sections.faq.title' => ['nullable', 'string', 'max:80'],
            'sections.faq.items' => ['nullable', 'array', 'max:20'],
            'sections.faq.items.*.question' => ['nullable', 'string', 'max:160'],
            'sections.faq.items.*.answer' => ['nullable', 'string', 'max:800'],
            'sections.footer.text' => ['nullable', 'string', 'max:400'],
            'sections.hero.features' => ['nullable', 'array', 'max:3'],
            'sections.hero.features.*.title' => ['nullable', 'string', 'max:60'],
            'sections.hero.features.*.text' => ['nullable', 'string', 'max:140'],
            'sections.hero.carousel.animation' => ['nullable', Rule::in(['fade', 'slide', 'zoom', 'flip', 'blur'])],
            'sections.hero.carousel.interval_seconds' => ['nullable', 'numeric', 'min:2', 'max:20'],
            'sections.hero.carousel.transition_ms' => ['nullable', 'integer', 'min:200', 'max:3000'],
            'sections.hero.carousel.hidden_media_ids' => ['nullable', 'array', 'max:50'],
            'sections.hero.carousel.hidden_media_ids.*' => ['integer'],
            'sections.hero.carousel.extra_slides' => ['nullable', 'array', 'max:12'],
            'sections.hero.carousel.extra_slides.*' => ['string', 'max:500', 'regex:#^/storage/landing-slides/#'],
            'sections.delivery.areas' => ['nullable', 'array', 'max:30'],
            'sections.delivery.areas.*' => ['nullable', 'string', 'max:40'],
            'sections.contact.phone' => ['nullable', 'string', 'max:30'],
            'sections.contact.email' => ['nullable', 'email', 'max:150'],
            'sections.combos' => ['nullable', 'array', 'max:12'],
            'sections.combos.*.id' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'sections.combos.*.name' => ['required', 'string', 'max:50'],
            'sections.combos.*.description' => ['nullable', 'string', 'max:100'],
            'sections.combos.*.badge' => ['nullable', 'string', 'max:20'],
            'sections.combos.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'sections.combos.*.items' => ['required', 'array', 'min:1', 'max:10'],
            'sections.combos.*.items.*.variant_id' => ['required', 'integer', $variantExists],
            'sections.combos.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:10'],
        ];
    }

    /** Rich text: up to 2,000 characters of HTML, but at most 400 characters a visitor can read. */
    private function reviewTextRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && mb_strlen(html_entity_decode(strip_tags($value))) > 400) {
                $fail('The review text can be at most 400 characters, not counting formatting.');
            }
        };
    }

    /**
     * DISC-65: the Bangla switch and the language a visitor sees first.
     *
     * @return array<string, mixed>
     */
    private function languageRules(): array
    {
        return [
            'bangla_enabled' => ['boolean'],
            'default_language' => ['nullable', Rule::in(LandingPage::LANGUAGES)],
        ];
    }

    /**
     * DISC-65: the Bangla text, with the same length limits as the English
     * field each one translates. Lists line up index-for-index with the
     * English lists; combos are keyed by combo id.
     *
     * @return array<string, mixed>
     */
    private function banglaSectionRules(): array
    {
        $text = fn (int $max): array => ['nullable', 'string', 'max:'.$max];

        return [
            'sections_bn' => ['nullable', 'array'],
            'sections_bn.hero.badge' => $text(40),
            'sections_bn.hero.headline' => $text(120),
            'sections_bn.hero.subheadline' => $text(250),
            'sections_bn.hero.cta_text' => $text(30),
            'sections_bn.hero.secondary_cta_text' => $text(30),
            'sections_bn.hero.features' => ['nullable', 'array', 'max:3'],
            'sections_bn.hero.features.*.title' => $text(60),
            'sections_bn.hero.features.*.text' => $text(140),
            'sections_bn.description.badge' => $text(40),
            'sections_bn.description.title' => $text(120),
            'sections_bn.description.custom_content' => $text(20000),
            'sections_bn.description.selection_title' => $text(60),
            'sections_bn.description.selection_hint' => $text(140),
            'sections_bn.gallery.title' => $text(60),
            'sections_bn.delivery.title' => $text(80),
            'sections_bn.delivery.text' => $text(400),
            'sections_bn.delivery.areas' => ['nullable', 'array', 'max:30'],
            'sections_bn.delivery.areas.*' => $text(40),
            'sections_bn.delivery.cta_text' => $text(30),
            'sections_bn.delivery.contact_label' => $text(60),
            'sections_bn.selection.title' => $text(80),
            'sections_bn.selection.subtitle' => $text(160),
            'sections_bn.selection.notes_label' => $text(40),
            'sections_bn.selection.notes_placeholder' => $text(100),
            'sections_bn.testimonials.title' => $text(80),
            'sections_bn.testimonials.items' => ['nullable', 'array', 'max:12'],
            'sections_bn.testimonials.items.*.name' => $text(60),
            'sections_bn.testimonials.items.*.text' => ['nullable', 'string', 'max:2000', $this->reviewTextRule()],
            'sections_bn.faq.title' => $text(80),
            'sections_bn.faq.items' => ['nullable', 'array', 'max:20'],
            'sections_bn.faq.items.*.question' => $text(160),
            'sections_bn.faq.items.*.answer' => $text(800),
            'sections_bn.footer.text' => $text(400),
            'sections_bn.combos' => ['nullable', 'array', 'max:12'],
            'sections_bn.combos.*.name' => $text(50),
            'sections_bn.combos.*.description' => $text(100),
            'sections_bn.combos.*.badge' => $text(20),
            'sections_bn.product.name' => $text(255),
            'sections_bn.product.description' => $text(20000),
            'sections_bn.product.attribute_names' => ['nullable', 'array', 'max:50'],
            'sections_bn.product.attribute_names.*.en' => ['required', 'string', 'max:255'],
            'sections_bn.product.attribute_names.*.bn' => $text(100),
            'sections_bn.product.value_names' => ['nullable', 'array', 'max:500'],
            'sections_bn.product.value_names.*.attribute' => ['required', 'string', 'max:255'],
            'sections_bn.product.value_names.*.en' => ['required', 'string', 'max:255'],
            'sections_bn.product.value_names.*.bn' => $text(100),
        ];
    }

    /** Stores one extra hero-carousel image and returns its public path for the page builder to save. */
    public function uploadSlide(Request $request, LandingPage $landingPage): JsonResponse
    {
        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif,avif,bmp', 'max:8192']]);

        return response()->json([
            'path' => '/storage/'.app(ImageOptimizer::class)->store($request->file('image'), 'landing-slides', alwaysWebp: true),
        ]);
    }

    /**
     * Stores one testimonial image (a phone screenshot or a photo) and returns
     * its public path for the page builder to save. Capped at 100 KB: these
     * pictures sit in a carousel that must load fast on a phone connection.
     */
    public function uploadTestimonialImage(Request $request, LandingPage $landingPage): JsonResponse
    {
        $request->validate(
            ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,avif,bmp', 'max:100']],
            ['image.max' => 'Each image must be 100 KB or smaller (50 KB is ideal). Compress it, or export it as WebP or JPG, and try again.'],
        );

        return response()->json([
            'path' => '/storage/'.app(ImageOptimizer::class)->store($request->file('image'), 'landing-testimonials', alwaysWebp: true),
        ]);
    }

    public function destroy(LandingPage $landingPage): RedirectResponse
    {
        $landingPage->delete();

        return redirect()->route('admin.landing-pages.index')->with('success', 'Landing page deleted.');
    }

    public function updateStatusMany(Request $request): RedirectResponse
    {
        $result = $this->updateStatusInBulk($request, LandingPage::class);

        return redirect()->route('admin.landing-pages.index')->with('success', $result['count'].' landing page(s) '.($result['active'] ? 'activated' : 'deactivated').'.');
    }

    public function destroyMany(Request $request): RedirectResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:landing_pages,id'],
        ])['ids'];

        LandingPage::whereIn('id', $ids)->delete();

        return redirect()->route('admin.landing-pages.index')->with('success', count($ids).' landing page(s) deleted.');
    }
}
