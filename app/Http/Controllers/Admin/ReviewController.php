<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Concerns\RecordsAdminActions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReviewRequest;
use App\Mail\ReviewApprovedMail;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Services\LoyaltyPointsService;
use App\Services\ReviewImageStorage;
use App\Support\AdminListUrl;
use App\Support\ReviewImageSettings;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;
use Throwable;

class ReviewController extends Controller
{
    use RecordsAdminActions;

    public function __construct(
        private readonly LoyaltyPointsService $loyalty,
        private readonly ReviewImageStorage $images,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        // DISC-166: this list is customer reviews only; admin-written reviews
        // have their own list (adminReviews) below.
        $reviews = Review::customerWritten()->with(['user:id,name,email', 'product:id,name,slug'])
            ->when($request->search, fn ($q) => $q->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$request->search}%"))
                ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$request->search}%")))
            ->when($request->status === 'approved', fn ($q) => $q->where('is_approved', true))
            ->when($request->status === 'pending', fn ($q) => $q->where('is_approved', false))
            ->latest()->paginate(20)->withQueryString();

        $pastLastPage = AdminListUrl::redirectIfPastLastPage($reviews, $request);

        if ($pastLastPage !== null) {
            return $pastLastPage;
        }

        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();
        $can = [
            'create' => $admin->canAccess('reviews', 'create'),
            'update' => $admin->canAccess('reviews', 'update'),
            'delete' => $admin->canAccess('reviews', 'delete'),
        ];

        return Inertia::render('admin/reviews/index', [
            'reviews' => $reviews,
            'filters' => $request->only(['search', 'status']),
            // DISC-166: reviews admins wrote on a customer's behalf.
            'adminReviews' => Review::adminWritten()
                ->with('product:id,name,slug,category_id,sub_category_id')
                ->latest()->latest('id')
                ->paginate(20, pageName: 'admin_page')->withQueryString(),
            'can' => $can,
            'reviewCategories' => $can['create'] || $can['update'] ? $this->reviewCategories() : [],
            'reviewImageLimits' => [
                'max_photos' => ReviewImageSettings::ADMIN_MAX_PER_REVIEW,
                'max_file_kilobytes' => ReviewImageSettings::MAX_FILE_KILOBYTES,
                'min_side_pixels' => ReviewImageSettings::MIN_SIDE_PIXELS,
                'max_side_pixels' => ReviewImageSettings::MAX_SIDE_PIXELS,
                'stored_max_side_pixels' => ReviewImageSettings::STORED_MAX_SIDE_PIXELS,
            ],
            'reviewToday' => AdminReviewRequest::today(),
        ]);
    }

    /**
     * DISC-166: the Add/Edit Review modal's product list for the chosen
     * category (and sub-category, when one is chosen). Every product,
     * drafts and hidden ones included (owner decision).
     */
    public function products(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer'],
            'sub_category_id' => ['nullable', 'integer'],
        ]);

        $products = Product::query()
            ->where('category_id', $validated['category_id'])
            ->when(isset($validated['sub_category_id']), fn ($query) => $query->where('sub_category_id', $validated['sub_category_id']))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'is_active' => (bool) $product->is_active])
            ->values();

        return response()->json($products);
    }

    /**
     * DISC-166: a review an admin writes on a customer's behalf. It has no
     * customer account, is published at once, and earns no points and sends
     * no email.
     */
    public function store(AdminReviewRequest $request): RedirectResponse
    {
        $storedImages = $this->storeAdminImages($request);

        if ($storedImages === null) {
            return back()->withErrors(['images' => 'The photos could not be saved. Please try again.']);
        }

        try {
            DB::transaction(function () use ($request, $storedImages): void {
                $review = new Review([
                    'product_id' => $request->integer('product_id'),
                    'reviewer_name' => $request->string('reviewer_name')->trim()->toString(),
                    'rating' => $request->integer('rating'),
                    'body' => $request->string('body')->toString(),
                    'images' => $storedImages === [] ? null : $storedImages,
                    'is_approved' => true,
                ]);
                $review->forceFill([
                    'created_by_admin_id' => Auth::guard('admin')->id(),
                    'created_at' => $this->reviewTimestamp($request->string('reviewed_on')->toString(), null),
                ])->save();

                $this->recordAdminReviewAction($review, 'created');
            });
        } catch (Throwable $exception) {
            $this->images->delete($storedImages);

            throw $exception;
        }

        return back()->with('success', 'Review added.');
    }

    /**
     * DISC-166: edits an admin-written review. Removed photos leave the disk
     * once the change has committed.
     */
    public function update(AdminReviewRequest $request, Review $review): RedirectResponse
    {
        abort_unless($review->isAdminWritten(), 404);

        $newImages = $this->storeAdminImages($request);

        if ($newImages === null) {
            return back()->withErrors(['images' => 'The photos could not be saved. Please try again.']);
        }

        $keptImages = $request->keptImages();
        $removedImages = array_values(array_diff($review->images ?? [], $keptImages));
        $images = [...$keptImages, ...$newImages];

        try {
            DB::transaction(function () use ($request, $review, $images, $removedImages): void {
                $review->fill([
                    'product_id' => $request->integer('product_id'),
                    'reviewer_name' => $request->string('reviewer_name')->trim()->toString(),
                    'rating' => $request->integer('rating'),
                    'body' => $request->string('body')->toString(),
                    'images' => $images === [] ? null : $images,
                ]);
                $review->forceFill([
                    'created_at' => $this->reviewTimestamp($request->string('reviewed_on')->toString(), $review),
                ])->save();

                $this->recordAdminReviewAction($review, 'updated');

                DB::afterCommit(fn () => $this->images->delete($removedImages));
            });
        } catch (Throwable $exception) {
            $this->images->delete($newImages);

            throw $exception;
        }

        return back()->with('success', 'Review updated.');
    }

    /**
     * DISC-166: takes an admin-written review off the product page, or puts
     * it back, without deleting it.
     */
    public function visibility(Request $request, Review $review): RedirectResponse
    {
        abort_unless($review->isAdminWritten(), 404);

        $visible = $request->validate(['visible' => ['required', 'boolean']])['visible'];
        $visible = filter_var($visible, FILTER_VALIDATE_BOOLEAN);

        DB::transaction(function () use ($review, $visible): void {
            $wasVisible = (bool) Review::whereKey($review->id)->lockForUpdate()->value('is_approved');

            if ($wasVisible === $visible) {
                return;
            }

            $review->update(['is_approved' => $visible]);
            $this->recordAdminReviewAction($review, $visible ? 'shown' : 'hidden');
        });

        return back()->with('success', $visible ? 'Review is shown on the product page.' : 'Review is hidden from the product page.');
    }

    public function approve(Review $review): RedirectResponse
    {
        // DISC-166: admin-written reviews are shown/hidden, never moderated.
        abort_if($review->isAdminWritten(), 404);

        // Guard before the update, not after — re-approving an
        // already-approved review (e.g. a double-click) must not resend.
        $wasAlreadyApproved = DB::transaction(function () use ($review): bool {
            $wasApproved = (bool) Review::whereKey($review->id)->lockForUpdate()->value('is_approved');

            $review->update(['is_approved' => true]);
            $this->loyalty->grantReviewBonus($review);

            if (! $wasApproved) {
                $this->recordReviewDecision($review, 'approved', $wasApproved);
            }

            return $wasApproved;
        });

        if (! $wasAlreadyApproved && $review->user?->email) {
            Mail::to($review->user->email)->send((new ReviewApprovedMail($review))->afterCommit());
        }

        return back()->with('success', 'Review approved.');
    }

    public function reject(Review $review): RedirectResponse
    {
        abort_if($review->isAdminWritten(), 404);

        DB::transaction(function () use ($review): void {
            $wasApproved = (bool) Review::whereKey($review->id)->lockForUpdate()->value('is_approved');

            $review->update(['is_approved' => false]);

            // Rejecting a pending review changes no column, so the review's
            // last recorded decision tells a real rejection from a repeat.
            if ($wasApproved || $this->lastReviewDecision($review) !== 'rejected') {
                $this->recordReviewDecision($review, 'rejected', $wasApproved);
            }
        });

        return back()->with('success', 'Review rejected.');
    }

    public function destroy(Review $review): RedirectResponse
    {
        DB::transaction(function () use ($review): void {
            $review->delete();

            $this->recordReviewDecision($review, 'deleted', $review->is_approved);
        });

        return back()->with('success', 'Review deleted.');
    }

    /**
     * Identifies the review without its text, or who wrote it.
     */
    private function recordReviewDecision(Review $review, string $decision, bool $wasApproved): void
    {
        $this->recordAdminAction($decision, "Review #{$review->id} {$decision}", $review, [
            'product_id' => $review->product_id,
            'rating' => $review->rating,
            'was_approved' => $wasApproved,
            'is_approved' => $decision === 'approved',
        ]);
    }

    /**
     * Identifies the review by product, rating and visibility, like
     * recordReviewDecision() does for customer reviews.
     */
    private function recordAdminReviewAction(Review $review, string $event): void
    {
        $this->recordAdminAction($event, "Admin review #{$review->id} {$event}", $review, [
            'product_id' => $review->product_id,
            'rating' => $review->rating,
            'is_approved' => $review->is_approved,
            'photos' => count($review->images ?? []),
        ]);
    }

    /**
     * Stores the request's new photos as WebP before any row is written, so
     * no lock is held while images are encoded. Null when they couldn't be
     * saved (whatever was stored is already removed again).
     *
     * @return list<string>|null
     */
    private function storeAdminImages(AdminReviewRequest $request): ?array
    {
        try {
            return $this->images->store(array_values($request->file('images') ?? []), alwaysWebp: true);
        } catch (Throwable $exception) {
            Log::warning('[ReviewImages] Could not store admin review photos', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * The review's date as the admin picked it (a day in Bangladesh). Today
     * is now; an earlier day is noon Bangladesh time that day. An edit that
     * keeps the same day keeps the review's exact time.
     */
    private function reviewTimestamp(string $reviewedOn, ?Review $existing): CarbonInterface
    {
        if ($existing?->created_at !== null
            && $existing->created_at->copy()->setTimezone(AdminReviewRequest::TIMEZONE)->toDateString() === $reviewedOn) {
            return $existing->created_at;
        }

        if ($reviewedOn === AdminReviewRequest::today()) {
            return now();
        }

        return Date::parse($reviewedOn.' 12:00:00', AdminReviewRequest::TIMEZONE)->setTimezone(config('app.timezone'));
    }

    /**
     * Every category with its sub-categories, for the modal's two dropdowns.
     *
     * @return list<array{id: int, name: string, sub_categories: list<array{id: int, name: string}>}>
     */
    private function reviewCategories(): array
    {
        return Category::query()
            ->with(['subCategories' => fn ($query) => $query->orderBy('name')->select(['id', 'category_id', 'name'])])
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'sub_categories' => $category->subCategories
                    ->map(fn ($subCategory): array => ['id' => $subCategory->id, 'name' => $subCategory->name])
                    ->values()->all(),
            ])
            ->values()->all();
    }

    private function lastReviewDecision(Review $review): ?string
    {
        return Activity::query()
            ->where('subject_type', $review->getMorphClass())
            ->where('subject_id', $review->id)
            ->whereIn('event', ['approved', 'rejected'])
            ->latest('id')
            ->value('event');
    }
}
