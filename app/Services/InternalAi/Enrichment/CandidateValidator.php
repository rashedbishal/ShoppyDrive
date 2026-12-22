<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Enrichment;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiText;
use App\Services\InternalAi\InternalAiVocabulary;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Str;

/**
 * Decides what happens to a word found somewhere else. Nothing is activated just because a website lists it:
 * it must be the right language, related to the thing it is for, free of clashes with existing vocabulary,
 * other categories and action words, and not a word whose meaning depends on context. Anything doubtful
 * stays `pending` for an admin; anything unsafe is `rejected`; anything already known is `skip`.
 *
 * Verdict: ['action' => skip|reject|pending|active, 'reason', 'confidence', 'term', 'normalized', 'language', 'type'].
 */
final class CandidateValidator
{
    private const BASE_CONFIDENCE = ['label' => 0.9, 'translation' => 0.85, 'alias' => 0.8, 'redirect' => 0.75, 'catalogue' => 0.9, 'customer' => 0.4];

    public function __construct(
        private readonly InternalAiLanguage $language,
        private readonly InternalAiVocabularyLibrary $library,
        private readonly InternalAiVocabulary $vocabulary,
    ) {}

    /** en, bn, mixed (both scripts) or other (no letters). Banglish is Latin script, so it is told apart by its source. */
    public static function script(string $text): string
    {
        $bengali = preg_match('/\p{Bengali}/u', $text) === 1;
        $latin = preg_match('/\p{Latin}/u', $text) === 1;

        return match (true) {
            $bengali && $latin => 'mixed',
            $bengali => 'bn',
            $latin => 'en',
            default => 'other',
        };
    }

    public function normalize(string $term): string
    {
        $term = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $term) ?? $term;

        return $this->language->normalize(InternalAiText::foldBengali(trim($term)));
    }

    /**
     * @param  array<string, mixed>  $candidate  term, language (en|bn|bl), match, top_label, top_matches_query, entities, source
     * @param  array<string, mixed>  $subject  canonical, query, type, category_id
     * @return array<string, mixed>
     */
    public function assess(array $candidate, array $subject): array
    {
        $term = trim((string) ($candidate['term'] ?? ''));
        $n = $this->normalize($term);
        $declared = (string) ($candidate['language'] ?? 'en');
        $verdict = fn (string $action, string $reason, float $confidence = 0.0): array => [
            'action' => $action, 'reason' => $reason, 'confidence' => round($confidence, 2), 'term' => $term, 'normalized' => $n,
            'language' => $declared, 'type' => $this->type($subject, $declared),
        ];

        if (preg_match('/^[\p{L}\p{M}\p{N} \-]{2,60}$/u', $n) !== 1 || count(InternalAiText::tokens($n)) > 4 || preg_match('/\p{L}/u', $n) !== 1) {
            return $verdict('reject', 'Not a plain word or short phrase (letters, numbers, spaces, hyphen; at most 4 words).');
        }

        $script = self::script($n);

        if ($script === 'mixed' || $script === 'other') {
            return $verdict('reject', 'Mixes scripts or has no letters.');
        }

        if (($script === 'bn') !== ($declared === 'bn')) {
            return $verdict('reject', 'The text is not in the language the source says.');
        }

        if ($n === $this->normalize((string) $subject['canonical']) || Str::singular($n) === Str::singular($this->normalize((string) $subject['canonical']))) {
            return $verdict('skip', 'Same as the name it is for.');
        }

        if ($this->vocabulary->rejection($n) !== null) {
            return $verdict('reject', 'Contains a word that decides actions, refusals or confirmations.');
        }

        $confidence = self::BASE_CONFIDENCE[(string) ($candidate['match'] ?? 'alias')] ?? 0.6;
        $doubts = [];

        $known = $this->library->compiled();
        $folded = $this->foldedLibrary($known);
        $means = $folded['means'][$n] ?? null;

        if ($means !== null) {
            $same = $this->normalize((string) $means) === $this->normalize((string) $subject['canonical'])
                || Str::singular($this->normalize((string) $means)) === Str::singular($this->normalize((string) $subject['canonical']));

            return $same
                ? $verdict('skip', 'The built-in vocabulary already knows this.')
                : $verdict('pending', 'The built-in vocabulary already uses this for "'.$means.'".', min($confidence, 0.5));
        }

        if (isset($folded['contexts'][$n])) {
            $doubts[] = 'Its meaning depends on context in the built-in vocabulary.';
        }

        $clash = $this->catalogueClash($n, $subject);

        if ($clash === 'rejected') {
            return $verdict('reject', 'This is the name of a different category, sub-category, brand or product.');
        }

        if ($clash !== null) {
            $doubts[] = $clash;
        }

        if (! ($candidate['top_matches_query'] ?? true) || ! $this->related((string) ($candidate['top_label'] ?? ''), (string) ($subject['query'] ?? $subject['canonical']))) {
            $doubts[] = 'The source entry may not be about the same thing.';
            $confidence = min($confidence, 0.5);
        }

        if ((int) ($candidate['entities'] ?? 1) > 2) {
            $doubts[] = 'The source lists several different meanings for the name.';
            $confidence -= 0.15;
        }

        if ($script === 'en' && ! str_contains($n, ' ') && mb_strlen($n) <= 4) {
            $doubts[] = 'A very short single word is too generic to register globally.';
        }

        if ($doubts !== []) {
            return $verdict('pending', implode(' ', $doubts), min($confidence, 0.79));
        }

        return $verdict($confidence >= (float) config('internal_ai_enrichment.auto_activate_confidence', 0.8) ? 'active' : 'pending', $confidence >= (float) config('internal_ai_enrichment.auto_activate_confidence', 0.8) ? 'Checked: related, no clash.' : 'Confidence is below the automatic threshold.', $confidence);
    }

    /** @var array{means: array<string, string>, contexts: array<string, true>}|null */
    private ?array $foldedLibrary = null;

    /**
     * The built-in vocabulary keyed the way candidates are keyed (ী/ূ folded), so a spelling variant of a built-in
     * Bengali word is still recognised as that word.
     *
     * @param  array<string, mixed>  $known
     * @return array{means: array<string, string>, contexts: array<string, true>}
     */
    private function foldedLibrary(array $known): array
    {
        if ($this->foldedLibrary !== null) {
            return $this->foldedLibrary;
        }

        $means = [];
        $contexts = [];

        foreach ([...$known['words'], ...$known['phrases']] as $key => $canonical) {
            $means[InternalAiText::foldBengali((string) $key)] ??= (string) $canonical;
            // The shop words themselves ("watch", "toy") map to themselves and are left out of the table: they are built-in too.
            $means[InternalAiText::foldBengali((string) $canonical)] ??= (string) $canonical;
        }

        foreach (array_keys($known['contexts']) as $key) {
            $contexts[InternalAiText::foldBengali((string) $key)] = true;
        }

        return $this->foldedLibrary = ['means' => $means, 'contexts' => $contexts];
    }

    /** rejected (it is another entity's name), a warning text (also used by products elsewhere), or null. */
    private function catalogueClash(string $n, array $subject): ?string
    {
        $lower = fn (string $name): string => $this->normalize($name);
        $subjectKey = $lower((string) $subject['canonical']);
        $own = ['category' => Category::class, 'subcategory' => SubCategory::class, 'brand' => Brand::class];

        foreach ([Category::class, SubCategory::class, Brand::class] as $model) {
            foreach ($model::query()->limit(500)->pluck('name') as $name) {
                if ($lower((string) $name) === $n && $lower((string) $name) !== $subjectKey) {
                    return 'rejected';
                }
            }
        }

        // A word that is a product's whole name would hijack that product's searches.
        if (Product::query()->visible()->whereRaw('lower(name) = ?', [mb_strtolower($n)])->exists()) {
            return 'rejected';
        }

        if (str_contains($n, ' ')) {
            return null;
        }

        // A single word that is part of a product or brand name may be a model or line name ("Max", "Pro", "Mini"):
        // registering it as a synonym of a category would turn those names into category searches.
        $escaped = addcslashes($n, '%_\\');
        $inProduct = Product::query()->visible()->where('name', 'like', '%'.$escaped.'%')->limit(30)->pluck('name')
            ->first(fn ($name): bool => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($n, '/').'(?![\p{L}\p{N}])/u', $lower((string) $name)) === 1);
        $inBrand = $inProduct === null ? Brand::query()->where('name', 'like', '%'.$escaped.'%')->limit(30)->pluck('name')
            ->first(fn ($name): bool => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($n, '/').'(?![\p{L}\p{N}])/u', $lower((string) $name)) === 1) : null;
        $where = $inProduct ?? $inBrand;

        return $where !== null ? 'It is also part of a product or brand name ("'.Str::limit((string) $where, 40).'"), possibly a model or line name.' : null;
    }

    private function related(string $label, string $query): bool
    {
        if ($label === '') {
            return true;
        }

        $a = Str::singular($this->normalize($label));
        $b = Str::singular($this->normalize($query));

        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }

    private function type(array $subject, string $language): string
    {
        if ($language === 'bn') {
            return 'bengali_translation';
        }

        if ($language === 'bl') {
            return 'banglish_variation';
        }

        return match ($subject['type'] ?? 'category') {
            'subcategory' => 'subcategory_synonym',
            'brand' => 'brand_alias',
            'attribute', 'attribute_value' => 'attribute',
            'product' => 'product_synonym',
            'feature' => 'feature',
            default => 'category_synonym',
        };
    }
}
