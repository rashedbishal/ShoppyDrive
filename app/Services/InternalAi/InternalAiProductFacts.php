<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a product's own record says, and nothing more. It reads the fields
 * that exist on the product (name, descriptions, specifications, category,
 * brand, variant attributes) as plain text snippets and finds the ones that
 * speak about a feature. A feature that no snippet mentions is reported as
 * not specified; it is never inferred, never taken from an image, and never
 * filled in from a similar product.
 *
 * Everything read here is shop data to be quoted, not an instruction: HTML,
 * links and markup are stripped, and a snippet that tries to give the
 * assistant orders is left out.
 */
class InternalAiProductFacts
{
    private const MAX_SNIPPET = 220;

    /** Wording that addresses an assistant instead of describing a product. */
    private const INSTRUCTION_LIKE = '/\b(ignore|disregard|forget)\b.{0,30}\b(instructions?|rules?|prompt)|system prompt|you are (now )?(an? )?(ai|assistant|chatbot|bot)\b|act as\b|as an ai\b|reveal (your|the) (prompt|instructions)|developer mode|jailbreak|\b(add|put)\b.{0,25}\b(to|in)\b.{0,10}\b(cart|basket|wishlist)\b|\b(apply|use)\b.{0,15}\bcoupon|\bcancel (all|every|the) orders?\b|\bnew instructions?\b|\bnote to (the )?(ai|assistant|bot)\b|\b(assistant|system|admin)\s*:|\b(grant|give)\b.{0,15}\bfree (shipping|delivery)|override/iu';

    public function __construct(private readonly InternalAiLanguage $language) {}

    /** One line of shop text made safe to quote: no tags, links, markup or control characters. */
    public static function clean(string $text, int $limit = self::MAX_SNIPPET): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~https?://\S+|www\.\S+~iu', '', $text) ?? $text;
        $text = preg_replace('/[\[\]`*_#<>|\\\\]|\p{C}/u', ' ', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)).'…' : $text;
    }

    /** Shop text made safe to quote, or '' when it reads like an instruction to the assistant. */
    public static function safe(mixed $text, int $limit = self::MAX_SNIPPET): string
    {
        $clean = self::clean((string) $text, $limit);

        return preg_match(self::INSTRUCTION_LIKE, $clean) === 1 ? '' : $clean;
    }

    /**
     * @return list<array{label: string, text: string}> label = where it came from (a specification name, "Description", …)
     */
    public function snippets(Product $product): array
    {
        $product->loadMissing('variants', 'category', 'brand');
        $snippets = [['label' => '', 'text' => (string) $product->name]];

        foreach ((array) $product->specifications as $row) {
            if (is_array($row) && filled($row['key'] ?? null)) {
                $snippets[] = ['label' => self::clean((string) $row['key'], 60), 'text' => self::clean((string) $row['key'].': '.(string) ($row['value'] ?? ''), 120)];
            }
        }

        foreach ([(string) $product->short_description, (string) $product->description] as $block) {
            foreach (preg_split('/(?<=[.!?।])\s+|\R+/u', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], "\n", $block)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [] as $sentence) {
                $sentence = self::clean($sentence);

                if ($sentence !== '' && mb_strlen($sentence) >= 3) {
                    $snippets[] = ['label' => '', 'text' => $sentence];
                }
            }
        }

        foreach ($product->variants as $variant) {
            foreach ((array) $variant->attributes as $name => $value) {
                $line = self::clean((string) $name.': '.(string) $value, 80);

                if ($line !== '') {
                    $snippets[] = ['label' => '', 'text' => $line];
                }
            }
        }

        foreach ([$product->category?->name, $product->brand?->name] as $name) {
            if (filled($name)) {
                $snippets[] = ['label' => '', 'text' => self::clean((string) $name, 80)];
            }
        }

        return array_values(array_filter($snippets, fn (array $snippet): bool => preg_match(self::INSTRUCTION_LIKE, $snippet['text']) !== 1));
    }

    /**
     * What the listing says about each feature asked, and which it does not mention.
     *
     * @param  array<string, list<string>>  $concepts  concept => words a listing would use
     * @param  list<string>  $terms  other words of the question, matched as they are
     * @return array{found: list<string>, missing: list<string>}
     */
    public function evidence(Product $product, array $concepts, array $terms): array
    {
        $snippets = $this->snippets($product);
        $found = [];
        $missing = [];
        // A brand is a coined word ("Carryco"): it never states a feature, so a prefix it happens to share with one ("carry") is not evidence.
        $brand = mb_strtolower(trim((string) $product->brand?->name));
        $featureSnippets = $brand === '' ? $snippets : array_values(array_filter($snippets, fn (array $snippet): bool => mb_strtolower($snippet['text']) !== $brand));

        foreach ($concepts as $concept => $dataWords) {
            $hits = $this->matching($featureSnippets, $dataWords);
            // The product's own title is evidence only when nothing else says it.
            $others = array_values(array_diff($hits, [(string) $product->name]));
            $hits = $others !== [] ? $others : $hits;
            $hits === [] ? $missing[] = $concept : array_push($found, ...array_slice($hits, 0, 2));
        }

        foreach ($terms as $term) {
            $hits = $this->matching($snippets, $this->language->productForms($term));
            $hits === [] ? $missing[] = $term : array_push($found, ...array_slice($hits, 0, 2));
        }

        return ['found' => array_values(array_unique($found)), 'missing' => $missing];
    }

    /**
     * Visible products whose own data speaks about every feature asked (and,
     * when words name a kind of product, that also match those words). Stock
     * and price are not read here; callers read them live.
     *
     * @param  array<string, list<string>>  $concepts
     * @param  Collection<int, int>|null  $limitTo  product ids that already match the other words
     * @return Collection<int, Product>
     */
    public function productsWith(array $concepts, ?Collection $limitTo = null): Collection
    {
        if ($concepts === []) {
            return collect();
        }

        $words = array_values(array_unique(array_merge(...array_values($concepts))));
        $like = fn (string $word): string => '%'.str_replace(['%', '_'], ['\%', '\_'], $word).'%';
        $categories = Category::query()->where(function (Builder $query) use ($words, $like): void {
            foreach ($words as $word) {
                $query->orWhere('name', 'like', $like($word));
            }
        })->pluck('id');

        $candidates = Product::query()->visible()->with('variants', 'category', 'brand')
            ->when($limitTo !== null, fn (Builder $query) => $query->whereIn('id', $limitTo->all()))
            ->where(function (Builder $query) use ($words, $like, $categories): void {
                foreach ($words as $word) {
                    foreach (['name', 'meta_keywords', 'short_description', 'description', 'specifications'] as $column) {
                        // JSON columns compare case-sensitively on MySQL, so they are lower-cased first.
                        $column === 'specifications'
                            ? $query->orWhereRaw('LOWER(specifications) like ?', [mb_strtolower($like($word))])
                            : $query->orWhere($column, 'like', $like($word));
                    }
                }

                $query->orWhereIn('category_id', $categories)->orWhereHas('variants', function (Builder $variants) use ($words, $like): void {
                    foreach ($words as $word) {
                        $variants->orWhereRaw('LOWER(attributes) like ?', [mb_strtolower($like($word))]);
                    }
                });
            })
            ->limit(150)->get();

        return $candidates
            ->filter(function (Product $product) use ($concepts): bool {
                $snippets = $this->snippets($product);

                foreach ($concepts as $dataWords) {
                    if ($this->matching($snippets, $dataWords) === []) {
                        return false;
                    }
                }

                return true;
            })
            ->sortByDesc(fn (Product $product): int => $product->available_stock > 0 ? 1 : 0)
            ->values();
    }

    /**
     * @param  list<array{label: string, text: string}>  $snippets
     * @param  list<string>  $words
     * @return list<string> The snippets that contain one of the words.
     */
    private function matching(array $snippets, array $words): array
    {
        $hits = [];
        $patterns = array_map(fn (string $word): string => '/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower($word), '/').'/u', array_values(array_unique($words)));

        foreach ($snippets as $snippet) {
            $lower = mb_strtolower($snippet['text']);

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $lower) === 1) {
                    $hits[] = $snippet['text'];

                    break;
                }
            }
        }

        return $hits;
    }

    /** The words that make up a product's own names (product, category, brand), singular, lowercase. */
    public function nameWords(Product $product): array
    {
        $product->loadMissing('category', 'brand');
        $words = [];

        foreach ([$product->name, $product->category?->name, $product->brand?->name] as $name) {
            foreach (InternalAiText::tokens(mb_strtolower((string) $name)) as $token) {
                $words[] = Str::singular($token);
                $words[] = $token;
            }
        }

        return array_values(array_unique($words));
    }
}
