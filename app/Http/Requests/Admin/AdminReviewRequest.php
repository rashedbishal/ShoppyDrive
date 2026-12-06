<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Review;
use App\Support\ReviewImageSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * DISC-166: the Add/Edit Review modal on Admin > Reviews, for a review an
 * admin writes on a customer's behalf. The customer's name and the rating are
 * required, and the review needs text, photos or both. Category and
 * sub-category only narrow the product list, so the product must belong to
 * them. Photos follow the customer review photo limits, up to
 * ReviewImageSettings::ADMIN_MAX_PER_REVIEW; on edit, `keep_images` lists the
 * saved photos to keep.
 */
class AdminReviewRequest extends FormRequest
{
    /** The review date means a day in Bangladesh, so "today" is Bangladesh's today. */
    public const TIMEZONE = 'Asia/Dhaka';

    public const EARLIEST_REVIEW_DATE = '2000-01-01';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $categoryId = $this->integer('category_id');
        $subCategoryId = $this->filled('sub_category_id') ? $this->integer('sub_category_id') : null;

        return [
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'sub_category_id' => [
                'nullable', 'integer',
                Rule::exists('sub_categories', 'id')->whereNull('deleted_at')->where('category_id', $categoryId),
            ],
            'product_id' => [
                'required', 'integer',
                Rule::exists('products', 'id')
                    ->whereNull('deleted_at')
                    ->where('category_id', $categoryId)
                    ->when($subCategoryId !== null, fn ($rule) => $rule->where('sub_category_id', $subCategoryId)),
            ],
            'reviewer_name' => ['required', 'string', 'max:60'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'body' => ['nullable', 'string', 'min:10', 'max:2000'],
            'reviewed_on' => [
                'required', 'date_format:Y-m-d',
                'after_or_equal:'.self::EARLIEST_REVIEW_DATE,
                'before_or_equal:'.self::today(),
            ],
            'images' => ['nullable', 'array', 'max:'.ReviewImageSettings::ADMIN_MAX_PER_REVIEW],
            'images.*' => [
                'file',
                'image',
                'mimes:'.implode(',', ReviewImageSettings::ALLOWED_EXTENSIONS),
                'max:'.ReviewImageSettings::MAX_FILE_KILOBYTES,
                'dimensions:min_width='.ReviewImageSettings::MIN_SIDE_PIXELS.',min_height='.ReviewImageSettings::MIN_SIDE_PIXELS
                    .',max_width='.ReviewImageSettings::MAX_SIDE_PIXELS.',max_height='.ReviewImageSettings::MAX_SIDE_PIXELS,
            ],
            'keep_images' => [$this->editedReview() === null ? 'prohibited' : 'nullable', 'array', 'max:'.ReviewImageSettings::ADMIN_MAX_PER_REVIEW],
            'keep_images.*' => ['string', 'distinct'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $savedImages = $this->editedReview()?->images ?? [];
                $keptImages = $this->keptImages();

                if (array_diff($keptImages, $savedImages) !== []) {
                    $validator->errors()->add('keep_images', 'A photo to keep is not one of this review\'s photos. Reload the page and try again.');

                    return;
                }

                $photoCount = count($keptImages) + count($this->file('images') ?? []);

                if ($photoCount > ReviewImageSettings::ADMIN_MAX_PER_REVIEW) {
                    $validator->errors()->add('images', 'A review can have up to '.ReviewImageSettings::ADMIN_MAX_PER_REVIEW.' photos.');
                }

                if ($photoCount === 0 && ! $this->filled('body')) {
                    $validator->errors()->add('body', 'Write the review or add at least one photo.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $megabytes = ReviewImageSettings::MAX_FILE_KILOBYTES / 1024;

        return [
            'category_id.required' => 'Choose a category.',
            'product_id.required' => 'Choose a product.',
            'product_id.exists' => 'Choose a product from the selected category and sub-category.',
            'sub_category_id.exists' => 'Choose a sub-category of the selected category.',
            'reviewer_name.required' => 'Enter the customer\'s name.',
            'reviewer_name.max' => 'The customer\'s name can be at most :max characters.',
            'rating.required' => 'Choose a star rating.',
            'body.min' => 'The review must be at least :min characters, or leave it empty and add a photo.',
            'body.max' => 'The review can be at most :max characters.',
            'reviewed_on.before_or_equal' => 'The review date can\'t be in the future.',
            'reviewed_on.after_or_equal' => 'Choose a review date from 2000 onwards.',
            'images.max' => 'A review can have up to :max photos.',
            'images.*.uploaded' => "A photo could not be uploaded. Photos must be {$megabytes} MB or smaller.",
            'images.*.max' => "Each photo must be {$megabytes} MB or smaller.",
            'images.*.image' => 'Photos must be JPG, PNG or WebP images.',
            'images.*.mimes' => 'Photos must be JPG, PNG or WebP images.',
            'images.*.dimensions' => 'Each photo must be at least '.ReviewImageSettings::MIN_SIDE_PIXELS.' × '.ReviewImageSettings::MIN_SIDE_PIXELS.' pixels, and no more than '.ReviewImageSettings::MAX_SIDE_PIXELS.' pixels on a side.',
        ];
    }

    /**
     * @return list<string>
     */
    public function keptImages(): array
    {
        return array_values(array_filter((array) $this->input('keep_images', []), 'is_string'));
    }

    public static function today(): string
    {
        return Carbon::now(self::TIMEZONE)->toDateString();
    }

    private function editedReview(): ?Review
    {
        $review = $this->route('review');

        return $review instanceof Review ? $review : null;
    }
}
