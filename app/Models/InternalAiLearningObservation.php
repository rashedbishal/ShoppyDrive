<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one kind of Groq-assisted customer message taught the Internal AI, with the evidence gathered so far. */
class InternalAiLearningObservation extends Model
{
    public const PROVISIONAL = 'provisional';

    public const ACTIVE = 'active';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    public const LAPSED = 'lapsed';

    protected $fillable = [
        'phrase_hash', 'phrase', 'language', 'intent', 'category', 'attribute', 'interpretation', 'context_terms', 'seen_days', 'confidence',
        'occurrences', 'groq_calls', 'tokens_in', 'tokens_out', 'status', 'status_reason', 'term_id', 'first_seen_at', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return ['context_terms' => 'array', 'seen_days' => 'array', 'confidence' => 'float', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    /** @return BelongsTo<InternalAiVocabularyTerm, $this> */
    public function term(): BelongsTo
    {
        return $this->belongsTo(InternalAiVocabularyTerm::class, 'term_id');
    }
}
