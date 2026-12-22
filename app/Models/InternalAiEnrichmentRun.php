<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One attempt to enrich the vocabulary for a category, sub-category, product, brand or attribute. */
class InternalAiEnrichmentRun extends Model
{
    public const SUBJECTS = ['category', 'subcategory', 'product', 'brand', 'attribute', 'attribute_value'];

    protected $fillable = ['subject_type', 'subject_id', 'status', 'attempts', 'terms_found', 'terms_activated', 'terms_pending', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
