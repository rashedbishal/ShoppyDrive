<?php

namespace App\Models;

use Database\Factories\InternalAiVocabularyTermFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One way customers may say something, discovered from a reliable public source or the catalogue
 * and checked before use. Only `active` rows reach the Internal AI; `pending` rows wait for an admin.
 */
#[UseFactory(InternalAiVocabularyTermFactory::class)]
class InternalAiVocabularyTerm extends Model
{
    /** @use HasFactory<InternalAiVocabularyTermFactory> */
    use HasFactory;

    public const ACTIVE = 'active';

    public const PENDING = 'pending';

    /** A learned pattern trusted on trial (until `expires_at`) while evidence builds up. */
    public const PROVISIONAL = 'provisional';

    public const REJECTED = 'rejected';

    public const DEACTIVATED = 'deactivated';

    public const STATUSES = [self::ACTIVE, self::PROVISIONAL, self::PENDING, self::REJECTED, self::DEACTIVATED];

    public const TYPES = [
        'product_synonym', 'category_synonym', 'subcategory_synonym', 'brand_alias', 'attribute', 'feature',
        'specification', 'technical_terminology', 'bengali_translation', 'banglish_variation', 'learned_pattern',
    ];

    protected $fillable = [
        'term', 'normalized_term', 'canonical', 'canonical_key', 'language', 'vocabulary_type', 'category_id', 'sub_category_id',
        'product_id', 'alternatives', 'context_words', 'pattern_tokens', 'expires_at', 'source', 'source_ref', 'license', 'confidence', 'status', 'status_reason',
        'last_verified_at',
    ];

    protected function casts(): array
    {
        return [
            'alternatives' => 'array',
            'context_words' => 'array',
            'pattern_tokens' => 'array',
            'expires_at' => 'datetime',
            'confidence' => 'float',
            'reviewed_at' => 'datetime',
            'last_verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
