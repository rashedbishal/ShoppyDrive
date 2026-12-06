import { Head, Link, useForm } from '@inertiajs/react';
import { AnimatePresence } from 'framer-motion';
import { useEffect, useRef, useState } from 'react';
import { AdminReveal } from '@/components/admin/admin-motion';
import { FormPageHeader } from '@/components/admin/form-page-header';
import {
    ProductFormField as Field,
    productInputClass as inputClass,
} from '@/components/admin/product-form-field';
import { ProductSoldCountCard } from '@/components/admin/product-sold-count-card';
import type { SpecificationRow } from '@/components/admin/ProductSpecificationsManager';
import { ProductSpecificationsManager } from '@/components/admin/ProductSpecificationsManager';
import { StockPasswordDialog } from '@/components/admin/ProductStockGuard';
import type {
    VariantAttributeOption,
    VariantRow,
} from '@/components/admin/ProductVariantManager';
import { ProductVariantManager } from '@/components/admin/ProductVariantManager';
import { RichTextEditor } from '@/components/admin/RichTextEditor';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { CharCount } from '@/components/ui/char-count';
import { ComboboxField } from '@/components/ui/combobox';
import { MultiMediaUpload } from '@/components/ui/multi-media-upload';
import { Select } from '@/components/ui/select';
import { useAdminListUrl } from '@/hooks/use-admin-list-url';
import { belowCostWarning } from '@/lib/price-warnings';
import {
    remapProductMedia,
    replaceProductMediaItem,
} from '@/lib/product-media-form';
import { maxLength, minValue, required, validate } from '@/lib/validate';
import { buildMediaTagOptions } from '@/lib/variant-media-tags';
import { computeMinVariantPrice } from '@/lib/variant-pricing';
import { mediaSourceKey } from '@/lib/video-frame';

type Props = {
    categories: { id: number; name: string }[];
    subCategories: { id: number; name: string; category_id: number }[];
    brands: { id: number; name: string }[];
    variantAttributes: VariantAttributeOption[];
    /** The admin's product video limit, in MB (Admin › Settings). */
    maxVideoMb: number;
};

const FIELD_LABELS: Record<string, string> = {
    name: 'Product name',
    slug: 'Slug',
    sku: 'SKU',
    stock_password: 'Password for the stock change',
    short_description: 'Short description',
    description: 'Description',
    category_id: 'Category',
    sub_category_id: 'Sub-category',
    brand_id: 'Brand',
    price: 'Price',
    compare_price: 'Compare price',
    cost_price: 'Cost price',
    stock_quantity: 'Stock quantity',
    low_stock_threshold: 'Low stock threshold',
    sold_count: 'Sold count',
    images: 'Media',
    variants: 'Variants',
    meta_title: 'Meta title',
    meta_description: 'Meta description',
    meta_keywords: 'Meta keywords',
    free_delivery_min_qty: 'Free delivery minimum quantity',
};

/** A human name for an error key such as `variants.0.price` or `images.1`. */
function errorFieldLabel(field: string): string {
    if (FIELD_LABELS[field]) {
        return FIELD_LABELS[field];
    }

    const [group, index, key] = field.split('.');
    const row = Number(index) + 1;

    if (group === 'images') {
        return 'Media';
    }

    if (group === 'variants' && key) {
        return `Variant ${row} ${key.replace(/_/g, ' ')}`;
    }

    if (group === 'specifications') {
        return `Specification ${row} ${key ?? ''}`.trim();
    }

    return FIELD_LABELS[group] ?? field.replace(/[._]/g, ' ');
}

/** The editor leaves markup like <p><br></p> when emptied, so look at the visible text. */
function isRichTextEmpty(html: string): boolean {
    return (
        html
            .replace(/<[^>]*>/g, '')
            .replace(/&nbsp;/g, ' ')
            .trim() === ''
    );
}

export default function ProductCreate({
    categories,
    subCategories,
    brands,
    variantAttributes,
    maxVideoMb,
}: Props) {
    const listUrl = useAdminListUrl('admin.products.index');
    const {
        data,
        setData,
        post,
        transform,
        processing,
        errors,
        setError,
        clearErrors,
    } = useForm({
        name: '',
        slug: '',
        sku: '',
        short_description: '',
        description: '',
        specifications: [] as SpecificationRow[],
        category_id: '',
        sub_category_id: '',
        brand_id: '',
        price: '',
        compare_price: '',
        cost_price: '',
        stock_quantity: '0',
        low_stock_threshold: '5',
        // DISC-167: optional; blank is saved as 0.
        sold_count: '',
        is_active: true,
        is_featured: false,
        variant_attribute_ids: [] as number[],
        variants: [] as VariantRow[],
        cry_baby_enabled: false,
        images: [] as (File | string)[],
        media_tags: [] as (string | null)[],
        media_alts: [] as string[],
        media_posters: [] as (File | string | null)[],
        media_muted: [] as boolean[],
        primary_image_index: null as number | null,
        hover_image_index: null as number | null,
        meta_title: '',
        meta_description: '',
        meta_keywords: '',
    });

    const hasVariants = data.variant_attribute_ids.length > 0;

    const setImages = (files: (File | string)[]) => {
        setData((prev) => ({ ...prev, ...remapProductMedia(prev, files) }));
    };

    const replaceImage = (index: number, file: File) => {
        setData((prev) => ({
            ...prev,
            ...replaceProductMediaItem(prev, index, file),
        }));
    };

    const tagOptions = buildMediaTagOptions(
        data.variants,
        variantAttributes,
        data.variant_attribute_ids,
    );
    const minVariantPrice = computeMinVariantPrice(data.variants);

    const slugify = (name: string) =>
        name
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/(^-|-$)/g, '');

    const errorSummaryRef = useRef<HTMLDivElement>(null);
    const errorMessages = Object.entries(errors)
        .filter(([, message]) => Boolean(message))
        .map(([field, message]) => ({
            field,
            label: errorFieldLabel(field),
            message: String(message),
        }));

    useEffect(() => {
        if (errorMessages.length > 0) {
            errorSummaryRef.current?.scrollIntoView({
                behavior: 'smooth',
                block: 'start',
            });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [errors]);

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        clearErrors();
        const clientErrors: Record<string, string> = validate(data, {
            name: [required('The product name is required.'), maxLength(150)],
            slug: [required('The slug is required.'), maxLength(150)],
            category_id: [required('Choose a category.')],
            sub_category_id: [required('Choose a sub-category.')],
            short_description: [
                required('The short description is required.'),
                maxLength(255),
            ],
        });

        if (isRichTextEmpty(data.description)) {
            clientErrors.description = 'The description is required.';
        }

        if (data.images.length === 0) {
            clientErrors.images = 'Add at least one product image.';
        }

        data.specifications.forEach((row, index) => {
            if (!row.key.trim()) {
                clientErrors[`specifications.${index}.key`] =
                    'Key is required.';
            }

            if (!row.value.trim()) {
                clientErrors[`specifications.${index}.value`] =
                    'Value is required.';
            }
        });

        if (!hasVariants) {
            Object.assign(
                clientErrors,
                validate(data, {
                    price: [required('The price is required.'), minValue(0)],
                    stock_quantity: [
                        required('The stock quantity is required.'),
                        minValue(0),
                    ],
                }),
            );
        } else if (data.variants.length === 0) {
            clientErrors.variants =
                'Add at least one color/size variant, or turn off the variant toggles.';
        } else {
            let defaultCount = 0;
            data.variants.forEach((variant, index) => {
                if (!variant.price) {
                    clientErrors[`variants.${index}.price`] =
                        'The variant price is required.';
                }

                if (!variant.stock_quantity) {
                    clientErrors[`variants.${index}.stock_quantity`] =
                        'The variant stock quantity is required.';
                }

                if (variant.is_default) {
                    defaultCount++;
                }
            });

            if (defaultCount !== 1) {
                clientErrors.variants =
                    'Exactly one variant must be marked as the default.';
            }
        }

        if (Object.keys(clientErrors).length > 0) {
            setError(clientErrors);

            return;
        }

        // Owner decision 2026-11-14: a new product's starting stock needs the
        // admin's password (the server enforces it; this only asks first).
        if (hasStartingStock()) {
            setStockPasswordOpen(true);

            return;
        }

        save(null);
    };

    const [stockPasswordOpen, setStockPasswordOpen] = useState(false);

    const hasStartingStock = (): boolean =>
        hasVariants
            ? data.variants.some((row) => Number(row.stock_quantity || 0) > 0)
            : Number(data.stock_quantity || 0) > 0;

    const save = (stock: { password: string; reason: string } | null) => {
        transform((formData) =>
            stock
                ? {
                      ...formData,
                      stock_password: stock.password,
                      stock_reason: stock.reason,
                  }
                : formData,
        );
        post(route('admin.products.store'), {
            onSuccess: () => setStockPasswordOpen(false),
            onError: (formErrors) => {
                if (formErrors.stock_password) {
                    setStockPasswordOpen(true);
                }
            },
        });
    };

    return (
        <>
            <Head title="Add Product — Admin" />
            <div className="space-y-3">
                <FormPageHeader
                    title="Add Product"
                    description="Fill in the details below"
                    backHref={listUrl}
                    backLabel="Back to products"
                />
                <form
                    onSubmit={handleSubmit}
                    className="grid grid-cols-1 items-start gap-3 lg:grid-cols-[minmax(0,1fr)_340px]"
                >
                    <AnimatePresence initial={false}>
                        {errorMessages.length > 0 && (
                            <AdminReveal
                                key="error-summary"
                                className="lg:col-span-2"
                            >
                                <div
                                    ref={errorSummaryRef}
                                    data-form-error
                                    className="lg:col-span-2"
                                >
                                    <Alert variant="error">
                                        <AlertTitle>
                                            Couldn't create product — please fix
                                            the highlighted field
                                            {errorMessages.length > 1
                                                ? 's'
                                                : ''}
                                        </AlertTitle>
                                        <AlertDescription>
                                            <ul className="list-disc space-y-0.5 pl-4">
                                                {errorMessages.map(
                                                    (message, i) => (
                                                        <li key={i}>
                                                            <strong>
                                                                {message.label}
                                                            </strong>
                                                            : {message.message}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </AlertDescription>
                                    </Alert>
                                </div>
                            </AdminReveal>
                        )}
                    </AnimatePresence>
                    <div className="min-w-0 space-y-3">
                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Basic Info
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-2.5 pt-3">
                                <Field
                                    label="Product Name *"
                                    error={errors.name}
                                >
                                    <input
                                        maxLength={150}
                                        className={inputClass(errors.name)}
                                        value={data.name}
                                        onChange={(e) => {
                                            setData((prev) => ({
                                                ...prev,
                                                name: e.target.value,
                                                slug: slugify(e.target.value),
                                            }));
                                        }}
                                    />
                                    <CharCount
                                        value={data.name}
                                        max={150}
                                        className="mt-1 block text-right"
                                    />
                                </Field>
                                <Field label="Slug *" error={errors.slug}>
                                    <input
                                        maxLength={150}
                                        className={inputClass(errors.slug)}
                                        value={data.slug}
                                        onChange={(e) =>
                                            setData('slug', e.target.value)
                                        }
                                    />
                                    <CharCount
                                        value={data.slug}
                                        max={150}
                                        className="mt-1 block text-right"
                                    />
                                </Field>
                                <AnimatePresence initial={false}>
                                    {hasVariants ? (
                                        <AdminReveal key="sku-field-a">
                                            <p className="text-xs text-slate-600">
                                                SKU is set per color/size
                                                variant below instead, since
                                                each variant needs its own.
                                            </p>
                                        </AdminReveal>
                                    ) : (
                                        <AdminReveal key="sku-field-b">
                                            <Field
                                                label="SKU"
                                                error={errors.sku}
                                            >
                                                <input
                                                    maxLength={50}
                                                    className={inputClass(
                                                        errors.sku,
                                                    )}
                                                    value={data.sku}
                                                    onChange={(e) =>
                                                        setData(
                                                            'sku',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                                <CharCount
                                                    value={data.sku}
                                                    max={50}
                                                    className="mt-1 block text-right"
                                                />
                                            </Field>
                                        </AdminReveal>
                                    )}
                                </AnimatePresence>
                                <Field
                                    label="Short Description *"
                                    error={errors.short_description}
                                >
                                    <textarea
                                        maxLength={255}
                                        rows={2}
                                        className={`w-full rounded-lg border px-3 py-2 text-sm focus:ring-1 focus:outline-none ${errors.short_description ? 'border-red-400 focus:ring-red-400' : 'border-slate-200 focus:ring-brand'}`}
                                        value={data.short_description}
                                        onChange={(e) =>
                                            setData(
                                                'short_description',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <CharCount
                                        value={data.short_description}
                                        max={255}
                                        className="mt-1 block text-right"
                                    />
                                </Field>
                                <Field
                                    label="Description *"
                                    error={errors.description}
                                >
                                    <RichTextEditor
                                        value={data.description}
                                        maxLength={20000}
                                        onChange={(html) =>
                                            setData('description', html)
                                        }
                                    />
                                </Field>
                            </CardContent>
                        </Card>

                        <Card className="shadow-sm">
                            <CardContent className="pt-3">
                                <ProductSpecificationsManager
                                    specifications={data.specifications}
                                    onChange={(specifications) =>
                                        setData(
                                            'specifications',
                                            specifications,
                                        )
                                    }
                                    errors={errors}
                                    onClearError={(field) =>
                                        clearErrors(field as never)
                                    }
                                />
                            </CardContent>
                        </Card>

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Pricing & Stock
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-2.5 pt-3">
                                <AnimatePresence initial={false}>
                                    {(!hasVariants ||
                                        data.variants.length === 0) && (
                                        <AdminReveal key="pricing-fields">
                                            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                                                <Field
                                                    label="Price (৳) *"
                                                    error={errors.price}
                                                    warning={belowCostWarning(
                                                        data.price,
                                                        data.cost_price,
                                                    )}
                                                >
                                                    <input
                                                        max={99999999.99}
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        className={inputClass(
                                                            errors.price,
                                                        )}
                                                        value={data.price}
                                                        onChange={(e) =>
                                                            setData(
                                                                'price',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                                <Field
                                                    label="Compare Price (৳)"
                                                    error={errors.compare_price}
                                                >
                                                    <input
                                                        max={99999999.99}
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        className={inputClass(
                                                            errors.compare_price,
                                                        )}
                                                        value={
                                                            data.compare_price
                                                        }
                                                        onChange={(e) =>
                                                            setData(
                                                                'compare_price',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                                <Field
                                                    label="Cost Price (৳)"
                                                    error={errors.cost_price}
                                                >
                                                    <input
                                                        max={99999999.99}
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        className={inputClass(
                                                            errors.cost_price,
                                                        )}
                                                        value={data.cost_price}
                                                        onChange={(e) =>
                                                            setData(
                                                                'cost_price',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                                <Field
                                                    label="Stock Qty *"
                                                    error={
                                                        errors.stock_quantity
                                                    }
                                                >
                                                    <input
                                                        max={9999999}
                                                        type="number"
                                                        min="0"
                                                        className={inputClass(
                                                            errors.stock_quantity,
                                                        )}
                                                        value={
                                                            data.stock_quantity
                                                        }
                                                        onChange={(e) =>
                                                            setData(
                                                                'stock_quantity',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                                <Field
                                                    label="Low Stock Alert"
                                                    error={
                                                        errors.low_stock_threshold
                                                    }
                                                >
                                                    <input
                                                        max={9999999}
                                                        type="number"
                                                        min="0"
                                                        className={inputClass(
                                                            errors.low_stock_threshold,
                                                        )}
                                                        value={
                                                            data.low_stock_threshold
                                                        }
                                                        onChange={(e) =>
                                                            setData(
                                                                'low_stock_threshold',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                            </div>
                                        </AdminReveal>
                                    )}
                                </AnimatePresence>

                                <div className="border-t border-slate-100 pt-4">
                                    <ProductVariantManager
                                        attributes={variantAttributes}
                                        selectedAttributeIds={
                                            data.variant_attribute_ids
                                        }
                                        variants={data.variants}
                                        onChange={(setup) =>
                                            setData((prev) => ({
                                                ...prev,
                                                ...setup,
                                            }))
                                        }
                                        errors={errors}
                                    />
                                    <AnimatePresence initial={false}>
                                        {hasVariants &&
                                            data.variants.length > 0 && (
                                                <AdminReveal key="computed-pricing">
                                                    <p className="mt-3 text-xs text-slate-600">
                                                        Computed from{' '}
                                                        {data.variants.length}{' '}
                                                        variant
                                                        {data.variants
                                                            .length === 1
                                                            ? ''
                                                            : 's'}
                                                        {minVariantPrice !==
                                                        null
                                                            ? ` — from ৳${minVariantPrice}`
                                                            : ' — enter a price for each variant'}
                                                    </p>
                                                </AdminReveal>
                                            )}
                                    </AnimatePresence>
                                </div>
                            </CardContent>
                        </Card>

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    SEO
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-2.5 pt-3">
                                <Field
                                    label="Meta Title"
                                    error={errors.meta_title}
                                >
                                    <input
                                        maxLength={70}
                                        className={inputClass(
                                            errors.meta_title,
                                        )}
                                        value={data.meta_title}
                                        onChange={(e) =>
                                            setData(
                                                'meta_title',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <CharCount
                                        value={data.meta_title}
                                        max={70}
                                        className="mt-1 block text-right"
                                    />
                                </Field>
                                <Field
                                    label="Meta Description"
                                    error={errors.meta_description}
                                >
                                    <textarea
                                        maxLength={160}
                                        rows={2}
                                        className={`w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:ring-1 focus:ring-brand focus:outline-none`}
                                        value={data.meta_description}
                                        onChange={(e) =>
                                            setData(
                                                'meta_description',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <CharCount
                                        value={data.meta_description}
                                        max={160}
                                        className="mt-1 block text-right"
                                    />
                                </Field>
                                <Field
                                    label="Search Keywords"
                                    error={errors.meta_keywords}
                                >
                                    <input
                                        maxLength={200}
                                        className={inputClass(
                                            errors.meta_keywords,
                                        )}
                                        value={data.meta_keywords}
                                        onChange={(e) =>
                                            setData(
                                                'meta_keywords',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <CharCount
                                        value={data.meta_keywords}
                                        max={200}
                                        className="mt-1 block text-right"
                                    />

                                    <p className="mt-1 text-xs text-slate-600">
                                        If this product's name is in Bangla, add
                                        its English name here (e.g. "shirt,
                                        t-shirt") so customers can find it by
                                        searching in English too.
                                    </p>
                                </Field>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="min-w-0 space-y-3">
                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Media *
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="pt-3">
                                <MultiMediaUpload
                                    value={data.images}
                                    onChange={setImages}
                                    onReplace={replaceImage}
                                    saveButtonLabel="Create Product"
                                    isSavedProduct={false}
                                    error={errors.images}
                                    maxVideoMb={maxVideoMb}
                                    tagOptions={tagOptions}
                                    tags={data.media_tags}
                                    primaryIndex={data.primary_image_index}
                                    hoverIndex={data.hover_image_index}
                                    onPrimaryChange={(index) =>
                                        setData((prev) => ({
                                            ...prev,
                                            primary_image_index: index,
                                            hover_image_index:
                                                prev.hover_image_index === index
                                                    ? null
                                                    : prev.hover_image_index,
                                        }))
                                    }
                                    onHoverChange={(index) =>
                                        setData('hover_image_index', index)
                                    }
                                    onTagChange={(index, tag) =>
                                        setData((prev) => {
                                            const next = [...prev.media_tags];
                                            next[index] = tag;

                                            return {
                                                ...prev,
                                                media_tags: next,
                                            };
                                        })
                                    }
                                    alts={data.media_alts}
                                    onAltChange={(index, alt) =>
                                        setData((prev) => {
                                            const next = [...prev.media_alts];
                                            next[index] = alt;

                                            return {
                                                ...prev,
                                                media_alts: next,
                                            };
                                        })
                                    }
                                    muted={data.media_muted}
                                    onMutedChange={(index, muted) =>
                                        setData((prev) => {
                                            const next = [...prev.media_muted];
                                            next[index] = muted;

                                            return {
                                                ...prev,
                                                media_muted: next,
                                            };
                                        })
                                    }
                                    posters={data.media_posters}
                                    onPosterChange={(item, poster) =>
                                        setData((prev) => {
                                            // The form deep-copies File objects, so match by what the file is.
                                            const index = prev.images.findIndex(
                                                (image) =>
                                                    mediaSourceKey(image) ===
                                                    mediaSourceKey(item),
                                            );

                                            if (index === -1) {
                                                return prev;
                                            }

                                            const next = [
                                                ...prev.media_posters,
                                            ];
                                            next[index] = poster;

                                            return {
                                                ...prev,
                                                media_posters: next,
                                            };
                                        })
                                    }
                                />
                                {errors.images &&
                                    typeof errors.images === 'string' && (
                                        <p className="mt-1 text-xs text-red-500">
                                            {errors.images}
                                        </p>
                                    )}
                                {Object.keys(errors)
                                    .filter(
                                        (k) =>
                                            k.startsWith('images.') ||
                                            k.startsWith('media_alts.') ||
                                            k.startsWith('media_posters.') ||
                                            k.startsWith('media_muted.'),
                                    )
                                    .map((k) => (
                                        <p
                                            key={k}
                                            className="mt-1 text-xs text-red-500"
                                        >
                                            {errors[k as keyof typeof errors]}
                                        </p>
                                    ))}
                            </CardContent>
                        </Card>

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Organisation
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-2.5 pt-3">
                                <Field
                                    label="Category *"
                                    error={errors.category_id}
                                >
                                    <ComboboxField
                                        value={data.category_id}
                                        onChange={(value) => {
                                            setData((prev) => ({
                                                ...prev,
                                                category_id: value,
                                                sub_category_id: '',
                                            }));
                                        }}
                                        options={categories.map((c) => ({
                                            value: String(c.id),
                                            label: c.name,
                                        }))}
                                        error={errors.category_id}
                                        placeholder="Search categories…"
                                        emptyMessage="No categories match that search."
                                        inputClassName="h-9"
                                    />
                                </Field>

                                <Field
                                    label="Sub-category *"
                                    error={errors.sub_category_id}
                                >
                                    <ComboboxField
                                        value={data.sub_category_id}
                                        onChange={(value) =>
                                            setData('sub_category_id', value)
                                        }
                                        options={subCategories
                                            .filter(
                                                (sc) =>
                                                    sc.category_id ===
                                                    Number(data.category_id),
                                            )
                                            .map((sc) => ({
                                                value: String(sc.id),
                                                label: sc.name,
                                            }))}
                                        error={errors.sub_category_id}
                                        placeholder="Search sub-categories…"
                                        emptyMessage="No sub-categories match that search."
                                        disabled={!data.category_id}
                                        inputClassName="h-9"
                                    />
                                </Field>

                                <Field label="Brand" error={errors.brand_id}>
                                    <Select
                                        selectClassName="h-9 w-full rounded-lg border border-slate-200 px-3 text-sm focus:ring-1 focus:ring-brand focus:outline-none"
                                        value={data.brand_id}
                                        onChange={(e) =>
                                            setData('brand_id', e.target.value)
                                        }
                                    >
                                        <option value="">— None —</option>
                                        {brands.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                {b.name}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                            </CardContent>
                        </Card>

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Visibility
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3 pt-3">
                                <label className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={data.is_active}
                                        onChange={(e) =>
                                            setData(
                                                'is_active',
                                                e.target.checked,
                                            )
                                        }
                                        className="size-4 rounded border-slate-300 accent-brand"
                                    />
                                    Active (visible in store)
                                </label>
                                <label className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={data.is_featured}
                                        onChange={(e) =>
                                            setData(
                                                'is_featured',
                                                e.target.checked,
                                            )
                                        }
                                        className="size-4 rounded border-slate-300 accent-brand"
                                    />
                                    Featured
                                </label>
                            </CardContent>
                        </Card>

                        <ProductSoldCountCard
                            value={data.sold_count}
                            error={errors.sold_count}
                            onChange={(value) => setData('sold_count', value)}
                        />

                        <Card className="shadow-sm">
                            <CardHeader className="border-b border-slate-100">
                                <CardTitle className="text-sm font-semibold text-slate-700">
                                    Easter Egg
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3 pt-3">
                                <label className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={data.cry_baby_enabled}
                                        onChange={(e) =>
                                            setData(
                                                'cry_baby_enabled',
                                                e.target.checked,
                                            )
                                        }
                                        className="size-4 rounded border-slate-300 accent-brand"
                                    />
                                    Crying baby on Add to Cart
                                </label>
                                <p className="text-xs text-slate-600">
                                    Plays the crying-baby GIF beside the Add to
                                    Cart button when a shopper lingers for a
                                    minute without adding the product, or
                                    removes it from the cart.
                                </p>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="sticky bottom-3 z-20 flex items-center justify-end gap-3 rounded-xl border border-slate-200 bg-white/95 p-3 shadow-lg backdrop-blur lg:col-span-2">
                        <Button asChild variant="outline">
                            <Link href={listUrl}>Cancel</Link>
                        </Button>
                        <Button
                            type="submit"
                            disabled={processing}
                            className="min-w-40 bg-brand text-brand-foreground hover:bg-brand-hover"
                        >
                            {processing ? 'Saving…' : 'Create Product'}
                        </Button>
                    </div>
                </form>
            </div>

            <StockPasswordDialog
                open={stockPasswordOpen}
                processing={processing}
                error={
                    (errors as Record<string, string | undefined>)
                        .stock_password
                }
                description="This new product starts with stock. Enter your password to create it. The starting stock is recorded in the Audit Trail."
                confirmLabel="Create product"
                onConfirm={(password, reason) => save({ password, reason })}
                onClose={() => setStockPasswordOpen(false)}
            />
        </>
    );
}
