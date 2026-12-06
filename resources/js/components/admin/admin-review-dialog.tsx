import { useForm } from '@inertiajs/react';
import { ImagePlus, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { CharCount } from '@/components/ui/char-count';
import { ComboboxField } from '@/components/ui/combobox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select';
import { StarRating } from '@/components/ui/star-rating';
import { Textarea } from '@/components/ui/textarea';

/** DISC-166: a review an admin wrote on a customer's behalf. */
export type AdminWrittenReview = {
    id: number;
    reviewer_name: string | null;
    rating: number;
    body: string;
    images?: string[] | null;
    is_approved: boolean;
    created_at: string;
    product: {
        id: number;
        name: string;
        slug: string;
        category_id: number | null;
        sub_category_id: number | null;
    } | null;
};

export type ReviewCategoryOption = {
    id: number;
    name: string;
    sub_categories: { id: number; name: string }[];
};

export type ReviewImageLimits = {
    max_photos: number;
    max_file_kilobytes: number;
    min_side_pixels: number;
    max_side_pixels: number;
    stored_max_side_pixels: number;
};

type ProductOption = { id: number; name: string; is_active: boolean };

type FormData = {
    category_id: string;
    sub_category_id: string;
    product_id: string;
    reviewer_name: string;
    rating: number;
    body: string;
    reviewed_on: string;
    images: File[];
    keep_images: string[];
    _method?: 'put';
};

const NAME_MAX = 60;
const BODY_MIN = 10;
const BODY_MAX = 2000;
const EARLIEST_DATE = '2000-01-01';
const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

/** The review's day in Bangladesh, as the server reads `reviewed_on`. */
function dhakaDate(isoDateTime: string): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Dhaka',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date(isoDateTime));
}

function imageSize(file: File): Promise<{ width: number; height: number }> {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const image = new Image();
        image.onload = () => {
            resolve({ width: image.naturalWidth, height: image.naturalHeight });
            URL.revokeObjectURL(url);
        };
        image.onerror = () => {
            reject(new Error('unreadable'));
            URL.revokeObjectURL(url);
        };
        image.src = url;
    });
}

export function AdminReviewDialog({
    open,
    onOpenChange,
    review,
    categories,
    limits,
    today,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The review being edited; null to add a new one. */
    review: AdminWrittenReview | null;
    categories: ReviewCategoryOption[];
    limits: ReviewImageLimits;
    today: string;
}): React.JSX.Element {
    const isEditing = review !== null;
    const initialData = (): FormData => ({
        category_id: review?.product?.category_id
            ? String(review.product.category_id)
            : '',
        sub_category_id: review?.product?.sub_category_id
            ? String(review.product.sub_category_id)
            : '',
        product_id: review?.product ? String(review.product.id) : '',
        reviewer_name: review?.reviewer_name ?? '',
        rating: review?.rating ?? 0,
        body: review?.body ?? '',
        reviewed_on: review ? dhakaDate(review.created_at) : today,
        images: [],
        keep_images: review?.images ?? [],
        ...(review ? { _method: 'put' as const } : {}),
    });

    const {
        data,
        setData,
        post,
        processing,
        errors,
        setError,
        clearErrors,
        reset,
    } = useForm<FormData>(initialData());
    const [products, setProducts] = useState<ProductOption[]>([]);
    const [loadingProducts, setLoadingProducts] = useState(false);
    const [photoError, setPhotoError] = useState<string | null>(null);
    const fileInput = useRef<HTMLInputElement>(null);

    const subCategories = useMemo(
        () =>
            categories.find(
                (category) => String(category.id) === data.category_id,
            )?.sub_categories ?? [],
        [categories, data.category_id],
    );

    // The product list follows the chosen category and sub-category.
    useEffect(() => {
        if (!open || !data.category_id) {
            // eslint-disable-next-line react-hooks/set-state-in-effect -- clearing the list when no category is chosen
            setProducts([]);

            return;
        }

        const controller = new AbortController();
        setLoadingProducts(true);

        fetch(
            route('admin.reviews.products', {
                category_id: data.category_id,
                ...(data.sub_category_id
                    ? { sub_category_id: data.sub_category_id }
                    : {}),
            }),
            {
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        )
            .then((response) => (response.ok ? response.json() : []))
            .then((list: ProductOption[]) => {
                setProducts(list);
                setLoadingProducts(false);
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setProducts([]);
                    setLoadingProducts(false);
                }
            });

        return () => controller.abort();
    }, [open, data.category_id, data.sub_category_id]);

    const previews = useMemo(
        () => data.images.map((file) => URL.createObjectURL(file)),
        [data.images],
    );

    useEffect(
        () => () => previews.forEach((url) => URL.revokeObjectURL(url)),
        [previews],
    );

    const photoCount = data.keep_images.length + data.images.length;
    const maxMegabytes = limits.max_file_kilobytes / 1024;

    const close = () => {
        onOpenChange(false);
        reset();
        clearErrors();
        setPhotoError(null);
    };

    const addPhotos = async (files: FileList | null) => {
        setPhotoError(null);

        if (!files || files.length === 0) {
            return;
        }

        const accepted: File[] = [];
        const problems: string[] = [];
        let room = limits.max_photos - photoCount;

        for (const file of Array.from(files)) {
            if (room <= 0) {
                problems.push(
                    `A review can have up to ${limits.max_photos} photos.`,
                );
                break;
            }

            if (!ACCEPTED_TYPES.includes(file.type)) {
                problems.push(`${file.name}: photos must be JPG, PNG or WebP.`);
                continue;
            }

            if (file.size > limits.max_file_kilobytes * 1024) {
                problems.push(
                    `${file.name}: each photo must be ${maxMegabytes} MB or smaller.`,
                );
                continue;
            }

            try {
                const { width, height } = await imageSize(file);

                if (
                    width < limits.min_side_pixels ||
                    height < limits.min_side_pixels ||
                    width > limits.max_side_pixels ||
                    height > limits.max_side_pixels
                ) {
                    problems.push(
                        `${file.name}: must be at least ${limits.min_side_pixels} × ${limits.min_side_pixels} pixels and at most ${limits.max_side_pixels} pixels on a side.`,
                    );
                    continue;
                }
            } catch {
                problems.push(`${file.name}: this image could not be read.`);
                continue;
            }

            accepted.push(file);
            room--;
        }

        if (accepted.length > 0) {
            setData('images', [...data.images, ...accepted]);
        }

        if (problems.length > 0) {
            setPhotoError(problems.join(' '));
        }

        if (fileInput.current) {
            fileInput.current.value = '';
        }
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        const clientErrors: Partial<Record<keyof FormData, string>> = {};
        const body = data.body.trim();

        if (!data.category_id) {
            clientErrors.category_id = 'Choose a category.';
        }

        if (!data.product_id) {
            clientErrors.product_id = 'Choose a product.';
        }

        if (!data.reviewer_name.trim()) {
            clientErrors.reviewer_name = "Enter the customer's name.";
        }

        if (data.rating < 1) {
            clientErrors.rating = 'Choose a star rating.';
        }

        if (body === '' && photoCount === 0) {
            clientErrors.body = 'Write the review or add at least one photo.';
        } else if (body !== '' && body.length < BODY_MIN) {
            clientErrors.body = `The review must be at least ${BODY_MIN} characters, or leave it empty and add a photo.`;
        }

        if (!data.reviewed_on) {
            clientErrors.reviewed_on = 'Choose the review date.';
        } else if (data.reviewed_on > today) {
            clientErrors.reviewed_on =
                "The review date can't be in the future.";
        }

        if (Object.keys(clientErrors).length > 0) {
            clearErrors();
            setError(clientErrors);

            return;
        }

        const options = {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => close(),
        };

        if (review) {
            post(route('admin.reviews.update', review.id), options);
        } else {
            post(route('admin.reviews.store'), options);
        }
    };

    const imageErrors = Object.entries(errors)
        .filter(([key]) => key.startsWith('images') || key === 'keep_images')
        .map(([, message]) => message);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && close()}>
            <DialogContent
                appearance="premium"
                className="flex max-h-[90vh] flex-col sm:max-w-xl"
            >
                <DialogHeader className="pr-9">
                    <DialogTitle>
                        {isEditing ? 'Edit Review' : 'Add Review'}
                    </DialogTitle>
                    <DialogDescription>
                        A review written on a customer&apos;s behalf. It is
                        shown on the product page straight away.
                    </DialogDescription>
                </DialogHeader>

                <form
                    id="admin-review-form"
                    onSubmit={submit}
                    className="-mx-2 min-h-0 flex-1 space-y-4 overflow-y-auto px-2"
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Select
                            label="Category"
                            required
                            value={data.category_id}
                            onValueChange={(value) => {
                                setData((current) => ({
                                    ...current,
                                    category_id: value,
                                    sub_category_id: '',
                                    product_id: '',
                                }));
                            }}
                            error={errors.category_id}
                        >
                            <option value="">Choose a category</option>
                            {categories.map((category) => (
                                <option key={category.id} value={category.id}>
                                    {category.name}
                                </option>
                            ))}
                        </Select>
                        <Select
                            label="Sub-category (optional)"
                            value={data.sub_category_id}
                            disabled={
                                !data.category_id || subCategories.length === 0
                            }
                            onValueChange={(value) => {
                                setData((current) => ({
                                    ...current,
                                    sub_category_id: value,
                                    product_id: '',
                                }));
                            }}
                            error={errors.sub_category_id}
                        >
                            <option value="">All sub-categories</option>
                            {subCategories.map((subCategory) => (
                                <option
                                    key={subCategory.id}
                                    value={subCategory.id}
                                >
                                    {subCategory.name}
                                </option>
                            ))}
                        </Select>
                    </div>

                    <div className="space-y-1.5">
                        <Label>
                            Product <span className="text-red-600">*</span>
                        </Label>
                        <ComboboxField
                            value={data.product_id}
                            onChange={(value) => setData('product_id', value)}
                            options={products.map((product) => ({
                                value: String(product.id),
                                label: product.is_active
                                    ? product.name
                                    : `${product.name} (hidden)`,
                            }))}
                            disabled={!data.category_id || loadingProducts}
                            placeholder={
                                !data.category_id
                                    ? 'Choose a category first'
                                    : loadingProducts
                                      ? 'Loading products…'
                                      : 'Search products…'
                            }
                            emptyMessage="No products in this category."
                            error={errors.product_id}
                        />
                    </div>

                    <div className="space-y-1.5">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="admin_review_name">
                                Customer name{' '}
                                <span className="text-red-600">*</span>
                            </Label>
                            <CharCount
                                value={data.reviewer_name}
                                max={NAME_MAX}
                            />
                        </div>
                        <input
                            id="admin_review_name"
                            type="text"
                            maxLength={NAME_MAX}
                            value={data.reviewer_name}
                            onChange={(event) =>
                                setData('reviewer_name', event.target.value)
                            }
                            className="h-9 w-full rounded-lg border border-slate-200 px-3 text-sm focus:border-brand focus:outline-none"
                        />
                        {errors.reviewer_name && (
                            <p className="text-xs text-red-600">
                                {errors.reviewer_name}
                            </p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <Label>
                            Rating <span className="text-red-600">*</span>
                        </Label>
                        <div>
                            <StarRating
                                rating={data.rating}
                                interactive
                                size="lg"
                                onChange={(rating) => setData('rating', rating)}
                            />
                        </div>
                        {errors.rating && (
                            <p className="text-xs text-red-600">
                                {errors.rating}
                            </p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="admin_review_body">Review</Label>
                            <CharCount value={data.body} max={BODY_MAX} />
                        </div>
                        <Textarea
                            id="admin_review_body"
                            rows={4}
                            maxLength={BODY_MAX}
                            value={data.body}
                            onChange={(event) =>
                                setData('body', event.target.value)
                            }
                        />
                        <p className="text-xs text-slate-500">
                            {BODY_MIN}–{BODY_MAX} characters. Optional when you
                            add a photo.
                        </p>
                        {errors.body && (
                            <p className="text-xs text-red-600">
                                {errors.body}
                            </p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <Label>Photos</Label>
                        <div className="flex flex-wrap gap-2">
                            {data.keep_images.map((image) => (
                                <div
                                    key={image}
                                    className="relative size-20 overflow-hidden rounded-lg border border-slate-200"
                                >
                                    <img
                                        src={image}
                                        alt="Review photo"
                                        className="h-full w-full object-cover"
                                    />
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData(
                                                'keep_images',
                                                data.keep_images.filter(
                                                    (kept) => kept !== image,
                                                ),
                                            )
                                        }
                                        aria-label="Remove photo (deleted when you save)"
                                        title="Remove photo (deleted when you save)"
                                        className="absolute top-1 right-1 rounded-full bg-black/60 p-0.5 text-white hover:bg-black/80"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            ))}
                            {data.images.map((file, index) => (
                                <div
                                    key={previews[index]}
                                    className="relative size-20 overflow-hidden rounded-lg border border-slate-200"
                                >
                                    <img
                                        src={previews[index]}
                                        alt={file.name}
                                        className="h-full w-full object-cover"
                                    />
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData(
                                                'images',
                                                data.images.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                        aria-label="Remove photo"
                                        title="Remove photo"
                                        className="absolute top-1 right-1 rounded-full bg-black/60 p-0.5 text-white hover:bg-black/80"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            ))}
                            {photoCount < limits.max_photos && (
                                <button
                                    type="button"
                                    onClick={() => fileInput.current?.click()}
                                    className="flex size-20 flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-slate-300 text-xs text-slate-500 hover:border-brand hover:text-brand"
                                >
                                    <ImagePlus className="size-5" />
                                    Add
                                </button>
                            )}
                        </div>
                        <input
                            ref={fileInput}
                            type="file"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            multiple
                            className="hidden"
                            onChange={(event) => addPhotos(event.target.files)}
                        />
                        <p className="text-xs text-slate-500">
                            Up to {limits.max_photos} photos · JPG, PNG or WebP
                            · {maxMegabytes} MB or smaller · at least{' '}
                            {limits.min_side_pixels} × {limits.min_side_pixels}{' '}
                            px. Saved as WebP, resized to at most{' '}
                            {limits.stored_max_side_pixels} px on the longest
                            side.
                        </p>
                        {photoError && (
                            <p className="text-xs text-red-600">{photoError}</p>
                        )}
                        {imageErrors.map((message) => (
                            <p key={message} className="text-xs text-red-600">
                                {message}
                            </p>
                        ))}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="admin_review_date">
                            Review date <span className="text-red-600">*</span>
                        </Label>
                        <input
                            id="admin_review_date"
                            type="date"
                            min={EARLIEST_DATE}
                            max={today}
                            value={data.reviewed_on}
                            onChange={(event) =>
                                setData('reviewed_on', event.target.value)
                            }
                            className="h-9 w-full rounded-lg border border-slate-200 px-3 text-sm focus:border-brand focus:outline-none sm:w-52"
                        />
                        {errors.reviewed_on && (
                            <p className="text-xs text-red-600">
                                {errors.reviewed_on}
                            </p>
                        )}
                    </div>
                </form>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={close}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="admin-review-form"
                        disabled={processing}
                        className="bg-brand text-brand-foreground hover:bg-brand-hover"
                    >
                        {processing
                            ? 'Saving…'
                            : isEditing
                              ? 'Save Changes'
                              : 'Add Review'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
