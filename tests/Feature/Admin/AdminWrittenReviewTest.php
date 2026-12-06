<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\actingAs;

/**
 * DISC-166: Admin > Reviews > Add Review: a review an admin writes on a
 * customer's behalf (no customer account, the typed name instead), shown on
 * the product page at once and counted like any approved review, kept in its
 * own list, edited, shown/hidden and deleted there.
 */
beforeEach(function () {
    Storage::fake('public');
    Mail::fake();

    $this->category = Category::factory()->create();
    $this->subCategory = SubCategory::factory()->create(['category_id' => $this->category->id]);
    $this->product = Product::factory()->create([
        'category_id' => $this->category->id,
        'sub_category_id' => $this->subCategory->id,
    ]);
    $this->admin = createAdmin();
    actingAs($this->admin, 'admin');
});

/** A real PNG upload, content-sniffed like a genuine photo. */
function adminReviewPhoto(string $name = 'photo.png', int $width = 400, int $height = 300): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 80, 40));
    $path = tempnam(sys_get_temp_dir(), 'admin-review');
    imagepng($image, $path);

    return new UploadedFile($path, $name, 'image/png', null, true);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adminReviewPayload(array $overrides = []): array
{
    return array_merge([
        'category_id' => test()->category->id,
        'sub_category_id' => test()->subCategory->id,
        'product_id' => test()->product->id,
        'reviewer_name' => 'Rahima Akter',
        'rating' => 4,
        'body' => 'Bought it for my son, he loves it. Good quality.',
        'reviewed_on' => Carbon::now('Asia/Dhaka')->toDateString(),
    ], $overrides);
}

/** The storefront sends a signed-in admin to the dashboard, so view it as a guest. */
function viewProductPageAsGuest(Product $product)
{
    auth('admin')->logout();

    return test()->get(route('product.show', $product->slug));
}

function storedReviewFile(string $url): string
{
    return substr($url, strlen('/storage/'));
}

test('an admin review is saved without a customer account and published at once', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $review = Review::sole();

    expect($review->user_id)->toBeNull()
        ->and($review->reviewer_name)->toBe('Rahima Akter')
        ->and($review->rating)->toBe(4)
        ->and($review->is_approved)->toBeTrue()
        ->and($review->order_id)->toBeNull()
        ->and($review->created_by_admin_id)->toBe($this->admin->id)
        ->and($review->isAdminWritten())->toBeTrue();

    Mail::assertNothingOutgoing();
    expect(Activity::query()->where('event', 'created')->where('subject_type', $review->getMorphClass())->where('subject_id', $review->id)->exists())->toBeTrue();
});

test('the product page shows an admin review and counts it with customer reviews', function () {
    Review::create([
        'product_id' => $this->product->id,
        'user_id' => User::factory()->create()->id,
        'rating' => 2,
        'body' => 'A customer review that was approved.',
        'is_approved' => true,
    ]);
    $this->post(route('admin.reviews.store'), adminReviewPayload(['rating' => 4]))->assertSessionHasNoErrors();

    viewProductPageAsGuest($this->product)
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.reviews_count', 2)
            ->where('product.average_rating', fn ($value) => (float) $value === 3.0)
            ->where('ratingBreakdown.4', 1)
            ->where('product.reviews', fn ($reviews) => collect($reviews)->contains(
                fn ($review) => $review['reviewer_name'] === 'Rahima Akter' && $review['user'] === null,
            )));
});

test('photos are stored as WebP, and a review may be photos only', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload([
        'body' => '',
        'images' => [adminReviewPhoto('one.png'), adminReviewPhoto('two.jpg')],
    ]))->assertSessionHasNoErrors();

    $review = Review::sole();

    expect($review->body)->toBe('')
        ->and($review->images)->toHaveCount(2);

    foreach ($review->images as $url) {
        expect($url)->toStartWith('/storage/reviews/')->toEndWith('.webp');
        Storage::disk('public')->assertExists(storedReviewFile($url));
        expect(getimagesize(Storage::disk('public')->path(storedReviewFile($url)))[2])->toBe(IMAGETYPE_WEBP);
    }
});

test('a photo is stored as WebP even when the WebP comes out larger', function () {
    // One flat colour in a palette PNG: its WebP copy is larger, so a
    // customer upload of it would be kept as PNG (ImageOptimizer).
    $image = imagecreate(300, 300);
    imagecolorallocate($image, 10, 120, 200);
    $path = tempnam(sys_get_temp_dir(), 'admin-review-flat');
    imagepng($image, $path, 9);

    $this->post(route('admin.reviews.store'), adminReviewPayload([
        'images' => [new UploadedFile($path, 'flat.png', 'image/png', null, true)],
    ]))->assertSessionHasNoErrors();

    expect(Review::sole()->images[0])->toEndWith('.webp');
});

test('the name, rating, product and date are required', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload([
        'reviewer_name' => '',
        'rating' => '',
        'product_id' => '',
        'category_id' => '',
        'reviewed_on' => '',
    ]))->assertSessionHasErrors(['reviewer_name', 'rating', 'product_id', 'category_id', 'reviewed_on']);

    expect(Review::count())->toBe(0);
});

test('a review needs text or at least one photo', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload(['body' => '']))
        ->assertSessionHasErrors(['body' => 'Write the review or add at least one photo.']);

    expect(Review::count())->toBe(0);
});

test('field limits are enforced', function (array $overrides, string $field) {
    $this->post(route('admin.reviews.store'), adminReviewPayload($overrides))->assertSessionHasErrors($field);

    expect(Review::count())->toBe(0);
})->with([
    'text too short' => [['body' => 'Too short'], 'body'],
    'text too long' => [['body' => str_repeat('a', 2001)], 'body'],
    'name too long' => [['reviewer_name' => str_repeat('a', 61)], 'reviewer_name'],
    'rating above 5' => [['rating' => 6], 'rating'],
    'rating below 1' => [['rating' => 0], 'rating'],
]);

test('more than five photos are refused', function () {
    $photos = array_map(fn (int $i) => adminReviewPhoto("p{$i}.png"), range(1, 6));

    $this->post(route('admin.reviews.store'), adminReviewPayload(['images' => $photos]))
        ->assertSessionHasErrors('images');

    expect(Review::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

test('photos must meet the size limits', function (UploadedFile $photo) {
    $this->post(route('admin.reviews.store'), adminReviewPayload(['images' => [$photo]]))
        ->assertSessionHasErrors('images.0');

    expect(Review::count())->toBe(0);
})->with([
    'smaller than 200 px' => fn () => adminReviewPhoto('small.png', 150, 300),
    'larger than 5 MB' => fn () => UploadedFile::fake()->image('big.jpg', 800, 800)->size(5121),
    'not an image' => fn () => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
]);

test('the review date can be in the past but not in the future', function () {
    $future = Carbon::now('Asia/Dhaka')->addDay()->toDateString();

    $this->post(route('admin.reviews.store'), adminReviewPayload(['reviewed_on' => $future]))
        ->assertSessionHasErrors('reviewed_on');

    $this->post(route('admin.reviews.store'), adminReviewPayload(['reviewed_on' => '2026-03-15']))
        ->assertSessionHasNoErrors();

    expect(Review::sole()->created_at->setTimezone('Asia/Dhaka')->toDateString())->toBe('2026-03-15');
});

test('the product must belong to the chosen category and sub-category', function () {
    $otherCategory = Category::factory()->create();
    $otherSubCategory = SubCategory::factory()->create(['category_id' => $this->category->id]);

    $this->post(route('admin.reviews.store'), adminReviewPayload(['category_id' => $otherCategory->id, 'sub_category_id' => null]))
        ->assertSessionHasErrors('product_id');
    $this->post(route('admin.reviews.store'), adminReviewPayload(['sub_category_id' => $otherSubCategory->id]))
        ->assertSessionHasErrors('product_id');
    $this->post(route('admin.reviews.store'), adminReviewPayload(['category_id' => $otherCategory->id, 'sub_category_id' => $this->subCategory->id]))
        ->assertSessionHasErrors('sub_category_id');

    $this->post(route('admin.reviews.store'), adminReviewPayload(['sub_category_id' => null]))
        ->assertSessionHasNoErrors();
});

test('the product list follows the category and sub-category and includes hidden products', function () {
    $draft = Product::factory()->create([
        'category_id' => $this->category->id,
        'sub_category_id' => null,
        'is_active' => false,
    ]);
    Product::factory()->create();

    $all = $this->getJson(route('admin.reviews.products', ['category_id' => $this->category->id]))->assertOk()->json();
    $narrowed = $this->getJson(route('admin.reviews.products', ['category_id' => $this->category->id, 'sub_category_id' => $this->subCategory->id]))->json();

    expect(collect($all)->pluck('id')->sort()->values()->all())->toBe(collect([$this->product->id, $draft->id])->sort()->values()->all())
        ->and(collect($all)->firstWhere('id', $draft->id)['is_active'])->toBeFalse()
        ->and(collect($narrowed)->pluck('id')->all())->toBe([$this->product->id]);
});

test('editing keeps chosen photos, deletes removed ones and adds new ones', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload([
        'images' => [adminReviewPhoto('keep.png'), adminReviewPhoto('drop.png')],
    ]))->assertSessionHasNoErrors();
    $review = Review::sole();
    [$kept, $dropped] = $review->images;
    $createdAt = $review->created_at;

    $this->put(route('admin.reviews.update', $review), adminReviewPayload([
        'reviewer_name' => 'Rahima A.',
        'rating' => 5,
        'body' => 'Updated text after talking to the customer.',
        'keep_images' => [$kept],
        'images' => [adminReviewPhoto('new.png')],
        'reviewed_on' => $createdAt->copy()->setTimezone('Asia/Dhaka')->toDateString(),
    ]))->assertSessionHasNoErrors();

    $review->refresh();

    expect($review->reviewer_name)->toBe('Rahima A.')
        ->and($review->rating)->toBe(5)
        ->and($review->images)->toHaveCount(2)
        ->and($review->images[0])->toBe($kept)
        ->and($review->created_at->equalTo($createdAt))->toBeTrue();
    Storage::disk('public')->assertExists(storedReviewFile($kept));
    Storage::disk('public')->assertMissing(storedReviewFile($dropped));
    Storage::disk('public')->assertExists(storedReviewFile($review->images[1]));
});

test('an edit may not keep a photo the review does not have', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertSessionHasNoErrors();

    $this->put(route('admin.reviews.update', Review::sole()), adminReviewPayload([
        'keep_images' => ['/storage/products/someone-elses.webp'],
    ]))->assertSessionHasErrors('keep_images');
});

test('removing every photo of a photo-only review needs text', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload(['body' => '', 'images' => [adminReviewPhoto()]]))->assertSessionHasNoErrors();
    $review = Review::sole();

    $this->put(route('admin.reviews.update', $review), adminReviewPayload(['body' => '']))
        ->assertSessionHasErrors('body');

    Storage::disk('public')->assertExists(storedReviewFile($review->fresh()->images[0]));
});

test('hiding takes an admin review off the product page and out of the counts, without counting as pending', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertSessionHasNoErrors();
    $review = Review::sole();

    $this->patch(route('admin.reviews.visibility', $review), ['visible' => false])->assertRedirect();
    expect($review->fresh()->is_approved)->toBeFalse();

    viewProductPageAsGuest($this->product)
        ->assertInertia(fn (Assert $page) => $page->where('product.reviews_count', 0)->where('product.reviews', []));
    actingAs($this->admin, 'admin');
    $this->get(route('admin.dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.pending_reviews', 0));

    $this->patch(route('admin.reviews.visibility', $review), ['visible' => true]);
    expect($review->fresh()->is_approved)->toBeTrue();
    expect(Activity::query()->where('subject_id', $review->id)->whereIn('event', ['hidden', 'shown'])->pluck('event')->all())->toBe(['hidden', 'shown']);
});

test('deleting an admin review removes its photos', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload(['images' => [adminReviewPhoto()]]))->assertSessionHasNoErrors();
    $review = Review::sole();
    $photo = storedReviewFile($review->images[0]);

    $this->delete(route('admin.reviews.destroy', $review))->assertRedirect();

    expect(Review::count())->toBe(0);
    Storage::disk('public')->assertMissing($photo);
});

test('admin reviews have their own list, apart from customer reviews', function () {
    $customerReview = Review::create([
        'product_id' => $this->product->id,
        'user_id' => User::factory()->create()->id,
        'rating' => 5,
        'body' => 'A customer review waiting for approval.',
        'is_approved' => false,
    ]);
    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertSessionHasNoErrors();
    $adminReview = Review::adminWritten()->sole();

    $this->get(route('admin.reviews.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('reviews.total', 1)
            ->where('reviews.data.0.id', $customerReview->id)
            ->where('adminReviews.total', 1)
            ->where('adminReviews.data.0.id', $adminReview->id)
            ->where('can', ['create' => true, 'update' => true, 'delete' => true])
            ->has('reviewCategories', 1));
});

test('customer moderation and admin-review actions stay apart', function () {
    $customerReview = Review::create([
        'product_id' => $this->product->id,
        'user_id' => User::factory()->create()->id,
        'rating' => 5,
        'body' => 'A customer review waiting for approval.',
        'is_approved' => false,
    ]);
    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertSessionHasNoErrors();
    $adminReview = Review::adminWritten()->sole();

    $this->patch(route('admin.reviews.approve', $adminReview))->assertNotFound();
    $this->patch(route('admin.reviews.reject', $adminReview))->assertNotFound();
    $this->patch(route('admin.reviews.visibility', $customerReview), ['visible' => true])->assertNotFound();
    $this->put(route('admin.reviews.update', $customerReview), adminReviewPayload())->assertNotFound();

    expect($adminReview->fresh()->is_approved)->toBeTrue()
        ->and($customerReview->fresh()->is_approved)->toBeFalse()
        ->and($customerReview->fresh()->user_id)->not->toBeNull();
});

test('adding needs the Reviews create permission, editing and hiding need update', function () {
    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertSessionHasNoErrors();
    $review = Review::sole();

    $viewer = Admin::create([
        'name' => 'Review Moderator', 'email' => 'moderator@example.com', 'password' => 'password',
        'permissions' => ['reviews' => ['view', 'update', 'delete']],
    ]);
    actingAs($viewer, 'admin');

    $this->post(route('admin.reviews.store'), adminReviewPayload())->assertForbidden();
    $this->patch(route('admin.reviews.visibility', $review), ['visible' => false])->assertRedirect();
    $this->get(route('admin.reviews.index'))
        ->assertInertia(fn (Assert $page) => $page->where('can.create', false)->where('can.update', true));

    $readOnly = Admin::create([
        'name' => 'Review Reader', 'email' => 'reader@example.com', 'password' => 'password',
        'permissions' => ['reviews' => ['view']],
    ]);
    actingAs($readOnly, 'admin');

    $this->put(route('admin.reviews.update', $review), adminReviewPayload())->assertForbidden();
    $this->patch(route('admin.reviews.visibility', $review), ['visible' => true])->assertForbidden();
    $this->get(route('admin.reviews.index'))
        ->assertInertia(fn (Assert $page) => $page->where('reviewCategories', []));

    expect(Review::count())->toBe(1);
});
