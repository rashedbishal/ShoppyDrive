import { Crop, Film, ImagePlus, MousePointer2, Star, Volume2, VolumeX, X } from 'lucide-react';
import React, { useRef, useState, useEffect } from 'react';
import { ImageCropDialog } from '@/components/admin/image-crop-dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import {
    ADMIN_IMAGE_ACCEPT,
    ADMIN_IMAGE_TYPES,
    isAdminImageFile,
    needsBrowserConversion,
    prepareAdminImage,
} from '@/lib/admin-image-format';
import { cropImage, isCroppableImage } from '@/lib/image-crop';
import { imageRecommendation, recommendedVideo, VIDEO_HOW_TO } from '@/lib/upload-recommendations';
import { cn } from '@/lib/utils';
import { captureVideoFrame, isVideoItem, mediaSourceKey } from '@/lib/video-frame';

// FSA-20: mirrors the backend limits in ProductRequest.php exactly (image
// and video caps differ because they're the same mixed-type field with very
// different reasonable size expectations; the video cap is the admin's
// setting, passed in as `maxVideoMb`). This is advisory UX only — a
// browser-reported File.type/size is trivially spoofable, so the backend's
// own content-sniffed, size-checked validation remains the real boundary;
// this only saves a legitimate admin an upload-then-rejection round trip.
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
/** Used only when no `maxVideoMb` is passed: the default product video limit (VideoUploadLimits). */
const DEFAULT_MAX_VIDEO_MB = 10;
const MAX_NEW_UPLOADS = 10;
/** DISC-98: mirrors ProductRequest::MAX_ALT_LENGTH. */
const MAX_ALT_LENGTH = 125;
/** DISC-107: mirrors ProductRequest::POSTER_MIMES and its 5MB cap (DISC-159: every still format but GIF). */
const ALLOWED_POSTER_TYPES = ADMIN_IMAGE_TYPES.filter((type) => type !== 'image/gif');
const MAX_POSTER_BYTES = 5 * 1024 * 1024;

interface MultiMediaUploadProps {
    value: (string | File)[];
    onChange: (files: (string | File)[]) => void;
    error?: string;
    className?: string;
    /** When provided, renders a small "relates to" select under each tile. */
    tagOptions?: { value: string; label: string }[];
    tags?: (string | null)[];
    onTagChange?: (index: number, tag: string | null) => void;
    /** The item shown as the product's default picture. */
    primaryIndex?: number | null;
    /** The image a product card swaps to on hover; null for no swap. */
    hoverIndex?: number | null;
    onPrimaryChange?: (index: number) => void;
    onHoverChange?: (index: number | null) => void;
    /** DISC-98: when provided, renders an alt text input under each image. */
    alts?: (string | null)[];
    onAltChange?: (index: number, alt: string) => void;
    /**
     * DISC-107: when provided, each video gets a thumbnail: captured from the
     * video automatically when it has none, or uploaded by the admin.
     */
    posters?: (File | string | null)[];
    /** Keyed by the media item itself, so a capture finishing after a reorder lands on the right video. */
    onPosterChange?: (item: string | File, poster: File | null) => void;
    /**
     * DISC-157: when provided, each video gets a Sound on / Muted toggle
     * (true = muted, by position).
     */
    muted?: boolean[];
    onMutedChange?: (index: number, muted: boolean) => void;
    /** DISC-157: saved video paths the server found to have no audio track; they show "This video has no sound" instead of the toggle. */
    silentVideos?: string[];
    /** Largest video, in MB, as set in Admin › Settings. Mirrors VideoUploadLimits::products(). */
    maxVideoMb?: number;
    /**
     * DISC-158: when provided, new photos open the 4:3 crop window one after
     * another, and each photo gets a Crop button. A cropped photo replaces
     * the item at the same position, keeping its tag, alt text and
     * default/hover choice (all stored by position).
     */
    onReplace?: (index: number, file: File) => void;
    /**
     * DISC-162: the form's save button, named in the "Remove this photo?"
     * confirmation ("Save Changes" on a saved product, "Create Product" on a
     * new one). With `isSavedProduct` the window also says leaving without
     * saving keeps the item.
     */
    saveButtonLabel?: string;
    isSavedProduct?: boolean;
}

/** DISC-158: new photos waiting for the crop window, in the order picked (videos and GIFs pass straight through). */
type CropQueue = { files: File[]; cropIndexes: number[]; position: number };

export function MultiMediaUpload({
    value,
    onChange,
    error,
    className,
    tagOptions,
    tags,
    onTagChange,
    primaryIndex,
    hoverIndex,
    onPrimaryChange,
    onHoverChange,
    alts,
    onAltChange,
    posters,
    onPosterChange,
    muted,
    onMutedChange,
    silentVideos,
    maxVideoMb = DEFAULT_MAX_VIDEO_MB,
    onReplace,
    saveButtonLabel = 'Save Changes',
    isSavedProduct = true,
}: MultiMediaUploadProps): React.JSX.Element {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const posterInputRef = useRef<HTMLInputElement>(null);
    const posterTarget = useRef<string | File | null>(null);
    const [previews, setPreviews] = useState<{ id: string; url: string; item: string | File; type: 'image' | 'video' }[]>([]);
    const [posterUrls, setPosterUrls] = useState<(string | null)[]>([]);
    /** Keyed by mediaSourceKey(): the form deep-copies File objects on every setData(key, value). */
    const [capturing, setCapturing] = useState<ReadonlySet<string>>(new Set());
    /** Videos being captured, or whose capture failed (never retried in a loop). */
    const posterAttempts = useRef(new Set<string>());
    const onPosterChangeRef = useRef(onPosterChange);
    const [clientError, setClientError] = useState<string | null>(null);
    const displayedError = clientError ?? error;
    /** DISC-159: a HEIC/TIFF photo is being converted before it's added. */
    const [converting, setConverting] = useState(false);
    /** The latest list, for adding files once a conversion finishes. */
    const valueRef = useRef(value);
    const onChangeRef = useRef(onChange);
    const [cropQueue, setCropQueue] = useState<CropQueue | null>(null);
    /** DISC-158: a photo already in the list being re-cropped (its position). */
    const [recropIndex, setRecropIndex] = useState<number | null>(null);
    const [cropping, setCropping] = useState(false);
    const [cropError, setCropError] = useState<string | null>(null);

    useEffect(() => {
        onPosterChangeRef.current = onPosterChange;
        valueRef.current = value;
        onChangeRef.current = onChange;
    });

    // The picture the crop window shows: the next queued file, or the listed item.
    const cropSource: File | string | null = cropQueue
        ? cropQueue.files[cropQueue.cropIndexes[cropQueue.position]]
        : recropIndex !== null
          ? (value[recropIndex] ?? null)
          : null;
    const cropKey = cropQueue ? `queue-${cropQueue.position}` : `item-${recropIndex}`;

    const finishQueue = (files: File[]) => {
        setCropQueue(null);
        setCropError(null);
        onChangeRef.current([...valueRef.current, ...files]);
    };

    const advanceQueue = (queue: CropQueue, files: File[]) => {
        if (queue.position + 1 >= queue.cropIndexes.length) {
            finishQueue(files);

            return;
        }

        setCropError(null);
        setCropQueue({ ...queue, files, position: queue.position + 1 });
    };

    const handleCrop = async (area: { x: number; y: number; width: number; height: number }) => {
        if (cropSource === null) {
            return;
        }

        setCropping(true);
        setCropError(null);

        try {
            const cropped = await cropImage(cropSource, area);

            if (cropped.size > MAX_IMAGE_BYTES) {
                setCropError('The cropped photo is larger than 5MB. Please choose a smaller image.');

                return;
            }

            if (cropQueue) {
                const files = cropQueue.files.map((file, index) =>
                    index === cropQueue.cropIndexes[cropQueue.position] ? cropped : file,
                );
                advanceQueue(cropQueue, files);
            } else if (recropIndex !== null) {
                onReplace?.(recropIndex, cropped);
                setRecropIndex(null);
            }
        } catch (cropFailure) {
            setCropError((cropFailure as Error).message);
        } finally {
            setCropping(false);
        }
    };

    // Owner decision (DISC-158): closing the window keeps the photo uncropped.
    const handleUseFull = () => {
        setCropError(null);

        if (cropQueue) {
            advanceQueue(cropQueue, cropQueue.files);
        } else {
            setRecropIndex(null);
        }
    };

    // DISC-107: a video without a thumbnail gets one from its own frame. A
    // removed thumbnail is captured again, so every video keeps one.
    useEffect(() => {
        if (!posters || !onPosterChangeRef.current) {
            return;
        }

        value.forEach((item, index) => {
            const key = mediaSourceKey(item);

            if (!isVideoItem(item) || posters[index] || posterAttempts.current.has(key)) {
                return;
            }

            posterAttempts.current.add(key);
            setCapturing((current) => new Set(current).add(key));

            void captureVideoFrame(item).then((file) => {
                setCapturing((current) => {
                    const next = new Set(current);
                    next.delete(key);

                    return next;
                });

                if (file) {
                    posterAttempts.current.delete(key);
                    onPosterChangeRef.current?.(item, file);
                }
            });
        });
    }, [value, posters]);

    useEffect(() => {
        const urls = (posters ?? []).map((poster) =>
            poster instanceof File ? URL.createObjectURL(poster) : (poster || null),
        );

        setPosterUrls(urls);

        return () => {
            (posters ?? []).forEach((poster, index) => {
                if (poster instanceof File && urls[index]) {
                    URL.revokeObjectURL(urls[index]);
                }
            });
        };
    }, [posters]);

    const choosePoster = (item: string | File) => {
        posterTarget.current = item;
        posterInputRef.current?.click();
    };

    const handlePosterFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        setClientError(null);
        const file = e.target.files?.[0];
        const item = posterTarget.current;
        e.target.value = '';

        if (!file || item === null) {
            return;
        }

        if (!isAdminImageFile(file, ALLOWED_POSTER_TYPES)) {
            setClientError(`"${file.name}" isn't a supported still image (no GIF).`);

            return;
        }

        if (file.size > MAX_POSTER_BYTES) {
            setClientError(`"${file.name}" is larger than 5MB. Please choose a smaller thumbnail.`);

            return;
        }

        let prepared: File;
        setConverting(needsBrowserConversion(file));

        try {
            prepared = await prepareAdminImage(file);
        } catch (conversionError) {
            setClientError((conversionError as Error).message);

            return;
        } finally {
            setConverting(false);
        }

        if (prepared.size > MAX_POSTER_BYTES) {
            setClientError(`"${file.name}" is larger than 5MB once converted. Please choose a smaller thumbnail.`);

            return;
        }

        onPosterChangeRef.current?.(item, prepared);
    };

    useEffect(() => {
        const nextPreviews = value.map((item, index) => {
            let url: string;
            let type: 'image' | 'video' = 'image';

            if (typeof item === 'string') {
                url = item;
                // Basic check for video extension if it's a URL
                const isVideo = /\.(mp4|webm|ogg|mov)$/i.test(item);
                type = isVideo ? 'video' : 'image';
                return { id: `string-${index}-${item}`, url, item, type };
            } else {
                url = URL.createObjectURL(item);
                type = item.type.startsWith('video/') ? 'video' : 'image';
                return { id: `file-${index}-${item.name}`, url, item, type };
            }
        });

        setPreviews(nextPreviews);

        return () => {
            nextPreviews.forEach((preview) => {
                if (preview.item instanceof File) {
                    URL.revokeObjectURL(preview.url);
                }
            });
        };
    }, [value]);

    const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        setClientError(null);

        if (!e.target.files || e.target.files.length === 0) {
            return;
        }

        const newFiles = Array.from(e.target.files);
        const resetInput = () => {
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        };

        const existingNewUploadCount = value.filter((item) => item instanceof File).length;

        if (existingNewUploadCount + newFiles.length > MAX_NEW_UPLOADS) {
            setClientError(`You can upload at most ${MAX_NEW_UPLOADS} new images or videos at once.`);
            resetInput();

            return;
        }

        for (const file of newFiles) {
            const isVideo = file.type.startsWith('video/');
            const isImage = !isVideo && isAdminImageFile(file);

            if (!isImage && !isVideo) {
                setClientError(`"${file.name}" isn't a supported image or video type.`);
                resetInput();

                return;
            }

            const maxBytes = isImage
                ? MAX_IMAGE_BYTES
                : maxVideoMb * 1024 * 1024;

            if (file.size > maxBytes) {
                setClientError(
                    isImage
                        ? `"${file.name}" is larger than 5MB. Please choose a smaller image.`
                        : `"${file.name}" is larger than ${maxVideoMb} MB. Please choose a smaller video. ${VIDEO_HOW_TO}`,
                );
                resetInput();

                return;
            }
        }

        resetInput();

        // DISC-159: HEIC/TIFF photos are converted here first (the server
        // can't read them); every other file is added exactly as picked.
        let prepared: File[];
        setConverting(newFiles.some(needsBrowserConversion));

        try {
            prepared = await Promise.all(newFiles.map(prepareAdminImage));
        } catch (conversionError) {
            setClientError((conversionError as Error).message);

            return;
        } finally {
            setConverting(false);
        }

        const tooLarge = prepared.find((file, index) => file !== newFiles[index] && file.size > MAX_IMAGE_BYTES);

        if (tooLarge) {
            setClientError(`"${tooLarge.name}" is larger than 5MB once converted. Please choose a smaller image.`);

            return;
        }

        const cropIndexes = onReplace
            ? prepared.flatMap((file, index) => (isCroppableImage(file) ? [index] : []))
            : [];

        if (cropIndexes.length === 0) {
            onChangeRef.current([...valueRef.current, ...prepared]);

            return;
        }

        setCropError(null);
        setCropQueue({ files: prepared, cropIndexes, position: 0 });
    };

    // DISC-162: the item waiting for the "Remove this photo?" answer.
    const [pendingRemoval, setPendingRemoval] = useState<string | File | null>(null);

    const handleRemove = (indexToRemove: number) => {
        setClientError(null);
        const next = value.filter((_, index) => index !== indexToRemove);
        onChange(next);
    };

    /** Found again by what it is, in case the list changed while the window was open. */
    const confirmRemoval = () => {
        const index = pendingRemoval === null ? -1 : value.findIndex((item) => mediaSourceKey(item) === mediaSourceKey(pendingRemoval));
        setPendingRemoval(null);

        if (index !== -1) {
            handleRemove(index);
        }
    };

    const pendingNoun = pendingRemoval !== null && isVideoItem(pendingRemoval) ? 'video' : 'photo';

    return (
        <div className={cn('w-full', className)}>
            <div className="grid grid-cols-[repeat(auto-fill,minmax(6rem,1fr))] items-start gap-3">
                {previews.map((preview, index) => (
                    <div key={preview.id} className="min-w-0 space-y-1.5">
                    <div
                        className="group relative aspect-square overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
                    >
                        {preview.type === 'video' ? (
                            <video
                                src={preview.url}
                                poster={posterUrls[index] ?? undefined}
                                className="h-full w-full object-cover"
                                muted
                                onMouseOver={(e) => (e.target as HTMLVideoElement).play()}
                                onMouseOut={(e) => {
                                    const v = e.target as HTMLVideoElement;
                                    v.pause();
                                    v.currentTime = 0;
                                }}
                            />
                        ) : (
                            <img
                                src={preview.url}
                                alt={`Preview ${index}`}
                                className="h-full w-full object-cover"
                                onError={(e) => {
                                    (e.target as HTMLImageElement).style.display = 'none';
                                }}
                            />
                        )}
                        {/* DISC-160: always visible (it used to appear only on mouse hover, so touch screens never showed it). Removes the item from the form only; saving deletes it. */}
                        <button
                            type="button"
                            onClick={() => setPendingRemoval(preview.item)}
                            title="Remove (deleted when you save the product)"
                            aria-label={`Remove ${preview.type === 'video' ? 'video' : 'picture'} ${index + 1}`}
                            className="absolute right-2 top-2 rounded-full bg-black/60 p-1.5 text-white backdrop-blur-sm transition-colors hover:bg-red-500"
                        >
                            <X className="size-3.5" />
                        </button>
                        {index === (primaryIndex ?? 0) && (
                            <span className="absolute bottom-0 left-0 right-0 bg-black/60 py-1 text-center text-[10px] font-bold text-white backdrop-blur-sm">
                                DEFAULT
                            </span>
                        )}
                        {index === hoverIndex && (
                            <span className="absolute bottom-0 left-0 right-0 bg-black/60 py-1 text-center text-[10px] font-bold text-white backdrop-blur-sm">
                                HOVER
                            </span>
                        )}
                        {preview.type === 'video' && (
                            <div className="absolute left-2 top-2 rounded-md bg-black/60 p-1 text-white backdrop-blur-sm">
                                <Film className="size-3" />
                            </div>
                        )}
                        {onReplace && preview.type === 'image' && isCroppableImage(preview.item) && (
                            <button
                                type="button"
                                title="Crop this picture to the 4:3 shape shoppers see"
                                aria-label={`Crop picture ${index + 1}`}
                                onClick={() => {
                                    setCropError(null);
                                    setRecropIndex(index);
                                }}
                                className="absolute left-2 top-2 flex items-center gap-1 rounded-full bg-black/60 px-2 py-1 text-[10px] font-semibold text-white backdrop-blur-sm transition-colors hover:bg-brand"
                            >
                                <Crop className="size-3" /> Crop
                            </button>
                        )}
                    </div>
                    {onPrimaryChange && preview.type === 'image' && (
                        <div className="grid gap-1">
                            <button
                                type="button"
                                aria-pressed={index === (primaryIndex ?? 0)}
                                title="Show this picture first: on cards, in search, in the cart and on the product page"
                                onClick={() => onPrimaryChange(index)}
                                className={cn(
                                    'flex w-full items-center justify-center gap-1 rounded-lg border px-1 py-1 text-[10px] font-semibold transition-colors',
                                    index === (primaryIndex ?? 0)
                                        ? 'border-amber-400 bg-amber-50 text-amber-700'
                                        : 'border-slate-200 text-slate-600 hover:border-slate-300',
                                )}
                            >
                                <Star className="size-3" /> Default
                            </button>
                            {index !== (primaryIndex ?? 0) && (
                                <button
                                    type="button"
                                    aria-pressed={index === hoverIndex}
                                    title="Show this picture when a shopper hovers over the product card. Click again to turn the swap off"
                                    onClick={() =>
                                        onHoverChange?.(
                                            index === hoverIndex ? null : index,
                                        )
                                    }
                                    className={cn(
                                        'flex w-full items-center justify-center gap-1 rounded-lg border px-1 py-1 text-[10px] font-semibold transition-colors',
                                        index === hoverIndex
                                            ? 'border-brand bg-brand/10 text-brand'
                                            : 'border-slate-200 text-slate-600 hover:border-slate-300',
                                    )}
                                >
                                    <MousePointer2 className="size-3" /> Hover
                                </button>
                            )}
                        </div>
                    )}
                    {tagOptions && (
                        <select
                            value={tags?.[index] ?? ''}
                            onChange={(e) =>
                                onTagChange?.(index, e.target.value || null)
                            }
                            className="w-full rounded-lg border border-slate-200 bg-white px-1.5 py-1 text-[11px] text-slate-600 focus:outline-none focus:ring-1 focus:ring-brand"
                        >
                            <option value="">General</option>
                            {tagOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    )}
                    {onMutedChange &&
                        preview.type === 'video' &&
                        (typeof preview.item === 'string' && silentVideos?.includes(preview.item) ? (
                            <p className="text-center text-[10px] text-slate-500">This video has no sound</p>
                        ) : (
                            <button
                                type="button"
                                aria-pressed={!muted?.[index]}
                                title={
                                    muted?.[index]
                                        ? 'Muted: starts by itself without sound; shoppers can turn sound on. Click to play with sound instead.'
                                        : 'Sound on: waits for a tap, then plays with sound. Click to mute it instead.'
                                }
                                onClick={() => onMutedChange(index, !muted?.[index])}
                                className={cn(
                                    'flex w-full items-center justify-center gap-1 rounded-lg border px-1 py-1 text-[10px] font-semibold transition-colors',
                                    muted?.[index]
                                        ? 'border-slate-200 text-slate-600 hover:border-slate-300'
                                        : 'border-brand/40 bg-brand/5 text-brand',
                                )}
                            >
                                {muted?.[index] ? <VolumeX className="size-3" /> : <Volume2 className="size-3" />}
                                {muted?.[index] ? 'Muted' : 'Sound on'}
                            </button>
                        ))}
                    {onPosterChange && preview.type === 'video' && (
                        <div className="grid gap-1">
                            <p className="text-center text-[10px] text-slate-600">
                                {capturing.has(mediaSourceKey(preview.item))
                                    ? 'Making thumbnail…'
                                    : posters?.[index]
                                      ? 'Thumbnail set'
                                      : 'No thumbnail'}
                            </p>
                            <button
                                type="button"
                                title="Upload your own still image for this video (any photo format except GIF, 5MB at most)"
                                onClick={() => choosePoster(preview.item)}
                                className="flex w-full items-center justify-center gap-1 rounded-lg border border-slate-200 px-1 py-1 text-[10px] font-semibold text-slate-600 transition-colors hover:border-slate-300"
                            >
                                {posters?.[index] ? 'Replace thumbnail' : 'Upload thumbnail'}
                            </button>
                            {posters?.[index] && (
                                <button
                                    type="button"
                                    title="Remove this thumbnail; a frame from the video is used instead"
                                    onClick={() => onPosterChange(preview.item, null)}
                                    className="flex w-full items-center justify-center gap-1 rounded-lg border border-slate-200 px-1 py-1 text-[10px] font-semibold text-slate-600 transition-colors hover:border-red-300 hover:text-red-600"
                                >
                                    Remove
                                </button>
                            )}
                        </div>
                    )}
                    {onAltChange &&
                        preview.type === 'image' &&
                        preview.url !== '/placeholder.svg' && (
                        <input
                            type="text"
                            value={alts?.[index] ?? ''}
                            maxLength={MAX_ALT_LENGTH}
                            placeholder="Alt text (optional)"
                            aria-label={`Alt text for picture ${index + 1}`}
                            onChange={(e) => onAltChange(index, e.target.value)}
                            className="w-full rounded-lg border border-slate-200 bg-white px-1.5 py-1 text-[11px] text-slate-600 placeholder:text-slate-400 focus:outline-none focus:ring-1 focus:ring-brand"
                        />
                    )}
                    </div>
                ))}

                <div
                    className={cn(
                        'flex aspect-square cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed p-2 text-center transition-colors hover:bg-slate-50',
                        displayedError ? 'border-red-500 bg-red-50' : 'border-slate-300 bg-white'
                    )}
                    onClick={() => fileInputRef.current?.click()}
                >
                    <div className="rounded-full bg-slate-100 p-2.5">
                        <ImagePlus className="size-5 text-slate-400" />
                    </div>
                    <p className="mt-1.5 text-xs leading-tight font-medium text-slate-600">
                        {converting ? 'Converting photo…' : 'Add Media'}
                    </p>
                    <p className="text-[10px] leading-tight text-slate-600">Images or Videos</p>
                </div>
            </div>

            <p className="mt-2 text-xs text-slate-600">
                Images: {imageRecommendation('1200 × 900 px (4:3)')} Larger
                images are accepted (up to 5MB), but smaller files load
                faster. Videos: {recommendedVideo(maxVideoMb)}, ideally 960 × 720 px
                (4:3). {VIDEO_HOW_TO}
            </p>

            {onPrimaryChange && previews.length > 0 && (
                <p className="mt-2 text-xs text-slate-600">
                    Default is the main picture shoppers see. Hover is the
                    picture a product card swaps to when hovered: choose one, or
                    leave it unset for no swap.
                </p>
            )}

            {onAltChange &&
                previews.some(
                    (preview) =>
                        preview.type === 'image' &&
                        preview.url !== '/placeholder.svg',
                ) && (
                <p className="mt-2 text-xs text-slate-600">
                    Alt text describes what a picture shows for shoppers who
                    can't see it (e.g. &quot;Gift box, open&quot;), in up to{' '}
                    {MAX_ALT_LENGTH} characters. Leave it empty to use the
                    product name.
                </p>
            )}

            {onPosterChange && previews.some((preview) => preview.type === 'video') && (
                <p className="mt-2 text-xs text-slate-600">
                    Each video shows a thumbnail until a shopper plays it, so
                    the video itself only downloads when wanted. A frame from 1
                    second into the video is used automatically; upload your
                    own still (same shape as the video) to replace it.
                </p>
            )}

            <input
                type="file"
                ref={fileInputRef}
                className="hidden"
                accept={`${ADMIN_IMAGE_ACCEPT},video/*`}
                multiple
                onChange={handleFileChange}
            />

            {onPosterChange && (
                <input
                    type="file"
                    ref={posterInputRef}
                    className="hidden"
                    accept={`${ALLOWED_POSTER_TYPES.join(',')},.heic,.heif,.tif,.tiff`}
                    onChange={handlePosterFileChange}
                />
            )}

            {displayedError && <p className="mt-2 text-xs text-red-500">{displayedError}</p>}

            {/* DISC-162: every ✕ asks first. */}
            <ConfirmDialog
                open={pendingRemoval !== null}
                onOpenChange={(open) => !open && setPendingRemoval(null)}
                title={`Remove this ${pendingNoun}?`}
                description={
                    isSavedProduct
                        ? `It's removed from this product when you click ${saveButtonLabel}. Until then you can leave without saving to keep it.`
                        : `It's removed when you click ${saveButtonLabel}.`
                }
                confirmLabel="Remove"
                onConfirm={confirmRemoval}
            />
            {onReplace && (
                <ImageCropDialog
                    image={cropSource}
                    imageKey={cropKey}
                    position={
                        cropQueue
                            ? { current: cropQueue.position + 1, total: cropQueue.cropIndexes.length }
                            : undefined
                    }
                    onCrop={(area) => void handleCrop(area)}
                    onUseFull={handleUseFull}
                    onUseAllRemaining={cropQueue ? () => finishQueue(cropQueue.files) : undefined}
                    busy={cropping}
                    error={cropError}
                />
            )}
        </div>
    );
}
