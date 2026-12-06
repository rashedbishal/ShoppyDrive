<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ReviewImageStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Review extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_id',
        'user_id',
        'reviewer_name',
        'order_id',
        'rating',
        'title',
        'body',
        'images',
        'is_approved',
    ];

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'is_approved' => 'boolean',
            'points_awarded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A deleted review takes its photos with it: whichever way it is
        // deleted (the admin's Delete is a soft delete), the files leave the
        // disk once the delete has committed, and a soft-deleted row no longer
        // points at files that are gone.
        static::deleted(function (Review $review): void {
            $images = $review->images;

            if (empty($images)) {
                return;
            }

            DB::afterCommit(fn () => app(ReviewImageStorage::class)->delete($images));

            if (! $review->isForceDeleting()) {
                $review->forceFill(['images' => null])->saveQuietly();
            }
        });
    }

    /**
     * DISC-166: a review an admin wrote on a customer's behalf. It has no
     * customer account behind it, only the name the admin typed.
     */
    public function isAdminWritten(): bool
    {
        return $this->user_id === null;
    }

    /**
     * @param  Builder<Review>  $query
     */
    public function scopeAdminWritten(Builder $query): void
    {
        $query->whereNull('user_id');
    }

    /**
     * @param  Builder<Review>  $query
     */
    public function scopeCustomerWritten(Builder $query): void
    {
        $query->whereNotNull('user_id');
    }

    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
