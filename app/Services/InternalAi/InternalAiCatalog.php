<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Category;
use App\Models\FlashSaleItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only product lookups for the Internal AI: which product and variant a
 * message means. Only publicly visible products, the same scope the
 * storefront and AiAssistantTools use. When it isn't certain it returns the
 * choices, so nothing is ever acted on by guesswork.
 */
class InternalAiCatalog
{
    /** Words that say what to do, not which product. */
    private const STOPWORDS = [
        'a', 'an', 'the', 'is', 'are', 'am', 'be', 'i', 'me', 'my', 'you', 'your', 'we', 'it', 'this', 'that', 'these', 'those', 'one', 'ones',
        'and', 'or', 'of', 'to', 'in', 'on', 'for', 'from', 'with', 'at', 'by', 'do', 'does', 'did', 'can', 'could', 'would', 'will', 'please',
        'have', 'has', 'any', 'some', 'there', 'what', 'which', 'how', 'much', 'many', 'show', 'tell', 'about', 'find', 'search', 'looking',
        'look', 'want', 'need', 'like', 'get', 'give', 'see', 'buy', 'order', 'add', 'put', 'remove', 'delete', 'change', 'update', 'cart',
        'basket', 'wishlist', 'wish', 'list', 'price', 'cost', 'stock', 'available', 'availability', 'details', 'detail', 'specification',
        'specifications', 'specs', 'spec', 'description', 'feature', 'features', 'review', 'reviews', 'rating', 'ratings', 'compare',
        'comparison', 'versus', 'vs', 'difference', 'between', 'similar', 'alternative', 'other', 'options', 'option', 'recommend',
        'suggest', 'recommendation', 'help', 'choose', 'pick', 'select', 'should', 'best', 'good', 'nice', 'under', 'below', 'less', 'than',
        'budget', 'taka', 'tk', 'bdt', 'product', 'products', 'item', 'items', 'quantity', 'qty', 'pcs', 'pc', 'piece', 'pieces', 'more',
        'first', 'second', 'third', 'fourth', 'fifth', '1st', '2nd', '3rd', '4th', '5th', 'them', 'all', 'also', 'sell', 'hi', 'hello',
        'ami', 'amar', 'amake', 'apni', 'apnar', 'apnader', 'koto', 'dam', 'daam', 'ache', 'ase', 'nai', 'chai', 'lagbe', 'ki', 'koro',
        'korte', 'korbo', 'korun', 'kore', 'din', 'dao', 'den', 'ta', 'ti', 'eta', 'ota', 'oita', 'gulo', 'er', 'taka', 'moddhe', 'dekhan', 'dekhao',
        'bhalo', 'valo', 'jonno', 'not', 'no', 'most', 'least', 'diye', 'chole', 'cholbe', 'chale', 'cholche', 'চলে', 'চলবে', 'চালানো', 'দিয়ে', 'useful', 'suitable', 'carry', 'use', 'using', 'used', 'kind', 'sort', 'type', 'something', 'anything', 'stuff', 'thing', 'things', 'around', 'approximately', 'approx', 'roughly', 'about', 'sold', 'out', 'restock', 'restocked', 'hobe', 'abar', 'back', 'soon', 'coming', 'again', 'later', 'kinbo', 'kinte', 'ekta', 'ektu', 'bolen', 'bolun', 'kichu', 'er', 'r', 'e', 'o',
        'আমি', 'আমার', 'আমাকে', 'আপনি', 'আপনার', 'আপনাদের', 'কি', 'কী', 'কত', 'দাম', 'আছে', 'নাই', 'নেই', 'চাই', 'লাগবে', 'এটা', 'ওটা', 'এটি',
        'টা', 'টি', 'গুলো', 'একটা', 'একটি', 'কিছু', 'ভালো', 'জন্য', 'মধ্যে', 'টাকা', 'টাকার', 'দেখান', 'দেখাও', 'বলুন', 'করুন', 'করো', 'দিন',
        'দাও', 'যোগ', 'বাদ', 'কার্ট', 'কার্টে', 'পণ্য', 'প্রোডাক্ট', 'কিনতে', 'কিনব', 'বিস্তারিত', 'সম্পর্কে', 'রিভিউ', 'স্টক', 'সাজেস্ট',
        'পরামর্শ', 'তুলনা', 'আর', 'ও', 'এবং', 'থেকে', 'মতো', 'এর', 'যে', 'কোন', 'কোনটা', 'হবে',
        'পাওয়া', 'যাবে', 'যায়', 'পাব', 'পাবো', 'দেওয়া', 'দেয়া', 'নাকি', 'above', 'over', 'below', 'within', 'least', 'minimum', 'maximum', 'max', 'min', 'pawa', 'jabe', 'jay', 'pabo', 'nibo', 'nebo', 'dekhacchi', 'aro', 'arekta', 'kom', 'beshi',
        // Filler of a follow-up: "ar wallet?" (and the wallet?), "no I meant the Pro", "আপনাদের কাছে ছাতা আছে?".
        'ar', 'ebong', 'meant', 'mean', 'kache', 'কাছে', 'apnara', 'rakhen', 'আপনারা', 'রাখেন',
        // Chat slang and Banglish glue: "wat is d price", "u hv umbrella", "2000 theke 3000 takar moddhe", "what about earbuds instead".
        'instead', 'wat', 'wats', 'whats', 'hv', 'hav', 'ur', 'dis', 'dat', 'btw', 'asap', 'bcz', 'coz', 'cuz', 'wht', 'whts', 'pls', 'plz', 'plzz', 'pleas', 'takar', 'takay', 'theke', 'porjonto', 'পর্যন্ত',
    ];

    /** The words that name an option, not a product: "red t-shirt in size L" looks for the t-shirt. */
    public const OPTION_LABELS = ['size', 'sizes', 'color', 'colour', 'colors', 'colours', 'সাইজ', 'রঙ', 'রং', 'রঙের', 'কালার'];

    public function __construct(private readonly InternalAiLanguage $language) {}

    /** @return list<string> The words of a message that could name a product. */
    public function terms(string $message): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}\-\']+/u', $message, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $named = null;

        return array_values(array_unique(array_filter(
            $words,
            fn (string $word): bool => (! in_array($word, self::STOPWORDS, true) || $this->isProductLineWord($word, $message, $named))
                && mb_strlen($word) >= 2
                && preg_match('/^\d+$/', $word) !== 1
                && preg_match('/^[\d\x{09E6}-\x{09EF}]+(?:-[\d\x{09E6}-\x{09EF}]+)+$/u', $word) !== 1,
        )));
    }

    /**
     * Words that are usually only conversation ("max 2000", "the best") but that a visible product's own name can
     * contain ("Bassline Max"): they stay search words when a product is named that way and no number is next to them.
     * Read from the live catalogue, so a product uploaded tomorrow is understood without a vocabulary change.
     *
     * @param  array<string, true>|null  $named
     */
    private function isProductLineWord(string $word, string $message, ?array &$named): bool
    {
        if (! in_array($word, ['max', 'maximum', 'min', 'minimum', 'best', 'good', 'nice'], true)) {
            return false;
        }

        if (preg_match('/\b'.$word.'\b\D{0,12}\d|\d\D{0,12}\b'.$word.'\b/u', $message) === 1) {
            return false;
        }

        $named ??= Cache::remember('internal-ai:product-line-words:'.InternalAiCatalogVersion::current(), 600, function (): array {
            $words = [];

            foreach (Product::query()->visible()->pluck('name') as $name) {
                foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                    $words[$part] = true;
                }
            }

            return $words;
        });

        return isset($named[$word]);
    }

    /**
     * Visible products matching the message, best first. `matched` counts how
     * many of the message's words appear in the name or search keywords; a
     * product whose whole name is in the message ranks above everything.
     *
     * @param  list<string>  $terms
     * @return Collection<int, array{product: Product, matched: int, exact: bool}>
     */
    public function search(string $message, array $terms): Collection
    {
        if ($terms === []) {
            return collect();
        }

        $forms = array_map(fn (string $term): array => $this->language->productForms($term), $terms);

        $products = Product::query()
            ->visible()
            ->where(function (Builder $query) use ($forms): void {
                foreach (array_merge(...$forms) as $form) {
                    $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $form).'%';
                    $query->orWhere('name', 'like', $like)->orWhere('meta_keywords', 'like', $like);
                }
            })
            ->with('variants');

        // Rank before cutting: on a big catalogue the best match must not fall outside the first 60 rows.
        $score = [];
        $bindings = [];

        foreach ($forms as $alternatives) {
            $parts = [];

            foreach ($alternatives as $form) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $form).'%';
                $parts[] = '(name LIKE ? OR meta_keywords LIKE ?)';
                array_push($bindings, $like, $like);
            }

            $score[] = 'CASE WHEN '.implode(' OR ', $parts).' THEN 1 ELSE 0 END';
        }

        $products = $products->orderByRaw('('.implode(' + ', $score).') DESC', $bindings)->orderByRaw('LENGTH(name)')->orderBy('id')->limit(60)->get();

        return $products
            ->map(function (Product $product) use ($forms, $message): array {
                $haystack = mb_strtolower($product->name.' '.$product->meta_keywords);
                $matched = 0;

                foreach ($forms as $alternatives) {
                    foreach ($alternatives as $form) {
                        // Start of a word only: "art" must not match "smart".
                        if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($form, '/').'/u', $haystack) === 1) {
                            $matched++;

                            break;
                        }
                    }
                }

                return ['product' => $product, 'matched' => $matched, 'exact' => InternalAiText::contains($message, $this->language->normalize($product->name))];
            })
            ->filter(fn (array $hit): bool => $hit['matched'] > 0 || $hit['exact'])
            // Words matched count first, so a product called "Ball" never
            // outranks "Magic Ball" for "magic ball".
            ->sortByDesc(fn (array $hit): int => $hit['matched'] * 100000 + ($hit['exact'] ? 1000 + mb_strlen($hit['product']->name) : 0))
            ->values()
            ->whenEmpty(fn (Collection $none): Collection => $this->searchListings($terms));
    }

    /**
     * Second tier, used only when no product name or keyword matched: the words
     * are looked up in what the shop wrote about its products (descriptions,
     * specifications, category, brand and variant values). Every word that is
     * not a colour or size must be found, so one stray word never brings in an
     * unrelated product. Read from the live tables on every call: nothing to go stale.
     *
     * @param  list<string>  $terms
     * @return Collection<int, array{product: Product, matched: int, exact: bool}>
     */
    /**
     * The root of an English word, so a word also finds its other forms ("fold", "folding") and "resists" finds "resistant".
     * Spelling only: this is lexical matching, not understanding of what the word means.
     *
     * @return list<string>
     */
    private static function stemOf(string $term): array
    {
        if (preg_match('/^[a-z]{5,}$/', $term) !== 1) {
            return [];
        }

        $root = preg_replace('/(ability|ibility|able|ible|ation|ment|ance|ence|ant|ent|ing|ion|ive|ed|er|es|s)$/', '', $term) ?? $term;
        $root = rtrim($root, 'e');

        return mb_strlen($root) >= 4 && $root !== $term ? [$root] : [];
    }

    private function searchListings(array $terms): Collection
    {
        $needed = array_values(array_filter($terms, fn (string $term): bool => ! $this->language->isOption($term) && ! in_array($term, self::OPTION_LABELS, true) && mb_strlen($term) >= 3));

        if ($needed === []) {
            return collect();
        }

        $forms = array_map(fn (string $term): array => array_values(array_unique(array_merge($this->language->productForms($term), self::stemOf($term)))), $needed);
        $like = fn (string $form): string => '%'.str_replace(['%', '_'], ['\\%', '\\_'], $form).'%';
        $matchingCategories = Category::query()->where(function (Builder $query) use ($forms, $like): void {
            foreach (array_merge(...$forms) as $form) {
                $query->orWhere('name', 'like', $like($form));
            }
        })->pluck('id');
        $matchingSubCategories = SubCategory::query()->where(function (Builder $query) use ($forms, $like): void {
            foreach (array_merge(...$forms) as $form) {
                $query->orWhere('name', 'like', $like($form));
            }
        })->pluck('id');

        $products = Product::query()->visible()->with('variants', 'category', 'subCategory', 'brand')
            ->where(function (Builder $query) use ($forms, $like, $matchingCategories, $matchingSubCategories): void {
                foreach (array_merge(...$forms) as $form) {
                    foreach (['short_description', 'description', 'specifications'] as $column) {
                        // JSON columns compare case-sensitively on MySQL, so they are lower-cased first.
                        $column === 'specifications'
                            ? $query->orWhereRaw('LOWER(specifications) like ?', [mb_strtolower($like($form))])
                            : $query->orWhere($column, 'like', $like($form));
                    }
                }

                $query->orWhereIn('category_id', $matchingCategories)->orWhereIn('sub_category_id', $matchingSubCategories)->orWhereHas('variants', function (Builder $variants) use ($forms, $like): void {
                    foreach (array_merge(...$forms) as $form) {
                        $variants->orWhereRaw('LOWER(attributes) like ?', [mb_strtolower($like($form))]);
                    }
                });
            })
            ->limit(80)->get();

        return $products
            ->map(function (Product $product) use ($forms): array {
                $haystack = mb_strtolower(InternalAiProductFacts::clean(implode(' ', [
                    $product->short_description, $product->description, json_encode((array) $product->specifications, JSON_UNESCAPED_UNICODE), $product->category?->name, $product->subCategory?->name,
                    $product->brand?->name, $product->variants->map(fn (ProductVariant $variant): string => implode(' ', (array) $variant->attributes))->implode(' '),
                ]), 6000));
                $matched = 0;

                foreach ($forms as $alternatives) {
                    foreach ($alternatives as $form) {
                        // A short word is matched whole ("light" is not "lightweight"); longer ones may carry an ending ("waterproofing").
                        if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($form, '/').(mb_strlen($form) <= 5 ? '(?![\p{L}\p{N}])' : '').'/u', $haystack) === 1) {
                            $matched++;

                            break;
                        }
                    }
                }

                return ['product' => $product, 'matched' => $matched, 'exact' => false, 'listing' => true];
            })
            ->filter(fn (array $hit): bool => $hit['matched'] >= count($forms))
            ->sortByDesc(fn (array $hit): int => $hit['product']->available_stock > 0 ? 1 : 0)
            ->values();
    }

    public function visible(int $productId): ?Product
    {
        return Product::query()->visible()->with('variants')->find($productId);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Product> In the order of $ids.
     */
    public function visibleMany(array $ids): Collection
    {
        $found = Product::query()->visible()->with('variants')->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn (int $id): ?Product => $found->get($id))->filter()->values();
    }

    /** What the customer would pay for one, using a running product-wide flash sale when there is one. */
    public function price(Product $product): float
    {
        return (float) (FlashSaleItem::activePricesForProducts([$product->id])[$product->id]['price'] ?? $product->price);
    }

    /**
     * Products in stock for a suggestion, filtered by words and a budget.
     * Featured ones come first; there is no taste or personalisation model.
     *
     * @param  list<string>  $terms
     * @return array{products: Collection<int, Product>, matchedTerms: bool}
     */
    public function suggestions(string $message, array $terms, ?float $maxPrice, ?float $minPrice = null, int $limit = 4, ?int $categoryId = null, ?int $brandId = null, bool $wholeGroup = false): array
    {
        $scored = $this->search($message, $terms)
            ->when($categoryId, fn (Collection $found) => $found->filter(fn (array $hit): bool => $hit['product']->category_id === $categoryId))
            ->when($brandId, fn (Collection $found) => $found->filter(fn (array $hit): bool => $hit['product']->brand_id === $brandId));

        // "smart watches": products that match every word come before those that match one
        // ("watch" alone), and colours or sizes are not part of a name.
        $needed = count(array_filter($terms, fn (string $term): bool => ! $this->language->isOption($term)));

        if ($needed >= 2 && $scored->contains(fn (array $hit): bool => $hit['matched'] >= $needed)) {
            $scored = $scored->filter(fn (array $hit): bool => $hit['matched'] >= $needed);
        }

        $hits = $scored->pluck('product')->values();
        $matchedTerms = $hits->isNotEmpty() || (($categoryId !== null || $brandId !== null) && $wholeGroup);

        // A named category or brand brings in everything in it, with the
        // products whose names match the words first ("shoes" also means sneakers).
        if ($hits->isNotEmpty() && ! $wholeGroup) {
            $pool = $hits;
        } else {
            $pool = $hits->concat(
                Product::query()->visible()->with('variants')
                    ->when($categoryId, fn (Builder $query) => $query->where('category_id', $categoryId))
                    ->when($brandId, fn (Builder $query) => $query->where('brand_id', $brandId))
                    ->orderByDesc('is_featured')->latest('published_at')->limit(100)->get(),
            )->unique('id')->values();
        }

        $flash = FlashSaleItem::activePricesForProducts($pool->pluck('id')->all());

        return [
            'matchedTerms' => $matchedTerms,
            'products' => $pool
                ->filter(function (Product $product) use ($flash, $maxPrice, $minPrice): bool {
                    $price = (float) ($flash[$product->id]['price'] ?? $product->price);

                    return $product->available_stock > 0 && ($maxPrice === null || $price <= $maxPrice) && ($minPrice === null || $price >= $minPrice);
                })
                ->take($limit)
                ->values(),
        ];
    }

    /**
     * The variants that fit the option words in the message, comparing whole
     * values only ("L" never matches "XL" or the word "Color").
     *
     * @return array{matches: Collection<int, ProductVariant>, mentioned: list<string>}
     */
    public function variants(Product $product, string $message): array
    {
        $mentioned = [];

        foreach ($product->variants as $variant) {
            foreach ((array) $variant->attributes as $value) {
                $value = mb_strtolower(trim((string) $value));

                if ($value !== '' && preg_match('/(?<![\p{L}\p{M}\p{N}\-\'])'.preg_quote($value, '/').'(?![\p{L}\p{N}\-\'])/u', $message) === 1) {
                    $mentioned[] = $value;
                }
            }
        }

        $mentioned = array_values(array_unique($mentioned));

        if ($mentioned === []) {
            return ['matches' => $product->variants, 'mentioned' => []];
        }

        return [
            'mentioned' => $mentioned,
            'matches' => $product->variants->filter(function (ProductVariant $variant) use ($mentioned): bool {
                $values = array_map(fn (mixed $value): string => mb_strtolower(trim((string) $value)), array_values((array) $variant->attributes));

                return array_diff($mentioned, $values) === [];
            })->values(),
        ];
    }
}
