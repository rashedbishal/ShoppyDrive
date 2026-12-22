<?php

namespace Database\Factories;

use App\Models\InternalAiVocabularyTerm;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InternalAiVocabularyTerm> */
class InternalAiVocabularyTermFactory extends Factory
{
    protected $model = InternalAiVocabularyTerm::class;

    public function definition(): array
    {
        $term = 'zork'.fake()->unique()->numerify('####');

        return [
            'term' => $term, 'normalized_term' => $term, 'canonical' => 'Widget', 'canonical_key' => 'widget', 'language' => 'en',
            'vocabulary_type' => 'product_synonym', 'source' => 'wikidata', 'confidence' => 0.9, 'status' => InternalAiVocabularyTerm::PENDING,
        ];
    }

    public function active(): static
    {
        return $this->state(['status' => InternalAiVocabularyTerm::ACTIVE]);
    }
}
