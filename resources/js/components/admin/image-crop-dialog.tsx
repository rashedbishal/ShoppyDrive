import { useEffect, useMemo, useState } from 'react';
import Cropper from 'react-easy-crop';
import type { Area, Point } from 'react-easy-crop';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { PRODUCT_PHOTO_ASPECT } from '@/lib/image-crop';

interface ImageCropDialogProps {
    /** The picture to crop (a picked file or a stored "/storage/..." URL); null keeps the window closed. */
    image: File | string | null;
    /** Changes for each new picture, so each one starts centred and zoomed out. */
    imageKey: string;
    /** "Photo 2 of 5" when several new photos are being added. */
    position?: { current: number; total: number };
    /** The crop, in the picture's own pixels. */
    onCrop: (area: Area) => void;
    /** "Use full image", and closing the window (owner decision: the photo is kept uncropped). */
    onUseFull: () => void;
    /** Shown while more photos wait: adds them all uncropped. */
    onUseAllRemaining?: () => void;
    /** The crop is being made; buttons and closing wait for it. */
    busy?: boolean;
    error?: string | null;
}

const MIN_ZOOM = 1;
const MAX_ZOOM = 4;

/**
 * DISC-158: a fixed 4:3 crop window (drag to move, scroll/pinch or the
 * slider to zoom), matching the storefront's product photo frames.
 */
export function ImageCropDialog({
    image,
    imageKey,
    position,
    onCrop,
    onUseFull,
    onUseAllRemaining,
    busy = false,
    error,
}: ImageCropDialogProps): React.JSX.Element {
    return (
        <Dialog
            open={image !== null}
            onOpenChange={(open) => {
                if (!open && !busy) {
                    onUseFull();
                }
            }}
        >
            <DialogContent
                appearance="premium"
                className="sm:max-w-2xl"
                onPointerDownOutside={(event) => event.preventDefault()}
            >
                <DialogTitle>
                    Crop photo
                    {position && position.total > 1
                        ? ` (${position.current} of ${position.total})`
                        : ''}
                </DialogTitle>
                <DialogDescription>
                    Drag to choose the part shoppers see; zoom with the slider
                    or your mouse wheel. The frame is 4:3, the shape of the
                    product photos on the website.
                </DialogDescription>

                {image !== null && (
                    <CropPanel
                        key={imageKey}
                        image={image}
                        remaining={
                            position ? position.total - position.current : 0
                        }
                        onCrop={onCrop}
                        onUseFull={onUseFull}
                        onUseAllRemaining={onUseAllRemaining}
                        busy={busy}
                        error={error}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function CropPanel({
    image,
    remaining,
    onCrop,
    onUseFull,
    onUseAllRemaining,
    busy,
    error,
}: Omit<ImageCropDialogProps, 'image' | 'imageKey' | 'position'> & {
    image: File | string;
    remaining: number;
}): React.JSX.Element {
    const [crop, setCrop] = useState<Point>({ x: 0, y: 0 });
    const [zoom, setZoom] = useState(MIN_ZOOM);
    const [area, setArea] = useState<Area | null>(null);
    const imageUrl = useMemo(
        () => (typeof image === 'string' ? image : URL.createObjectURL(image)),
        [image],
    );

    useEffect(
        () => () => {
            if (typeof image !== 'string') {
                URL.revokeObjectURL(imageUrl);
            }
        },
        [image, imageUrl],
    );

    return (
        <>
            <div className="relative h-[55vh] max-h-[28rem] min-h-64 overflow-hidden rounded-xl bg-slate-900">
                <Cropper
                    image={imageUrl}
                    crop={crop}
                    zoom={zoom}
                    minZoom={MIN_ZOOM}
                    maxZoom={MAX_ZOOM}
                    aspect={PRODUCT_PHOTO_ASPECT}
                    onCropChange={setCrop}
                    onZoomChange={setZoom}
                    onCropComplete={(_, pixels) => setArea(pixels)}
                />
            </div>

            <label className="flex items-center gap-3 text-xs text-slate-600">
                Zoom
                <input
                    type="range"
                    min={MIN_ZOOM}
                    max={MAX_ZOOM}
                    step={0.01}
                    value={zoom}
                    onChange={(event) => setZoom(Number(event.target.value))}
                    className="flex-1 accent-[var(--color-brand)]"
                    aria-label="Zoom"
                />
            </label>

            {error && <p className="text-xs text-red-500">{error}</p>}

            <div className="flex flex-wrap justify-end gap-2">
                {onUseAllRemaining && remaining > 0 && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={onUseAllRemaining}
                        className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:border-slate-300 disabled:opacity-50"
                    >
                        Use all remaining as-is ({remaining + 1})
                    </button>
                )}
                <button
                    type="button"
                    disabled={busy}
                    onClick={onUseFull}
                    className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:border-slate-300 disabled:opacity-50"
                >
                    Use full image
                </button>
                <button
                    type="button"
                    disabled={busy || area === null}
                    onClick={() => area && onCrop(area)}
                    className="rounded-lg bg-brand px-4 py-2 text-xs font-semibold text-white hover:opacity-90 disabled:opacity-50"
                >
                    {busy ? 'Cropping…' : 'Crop'}
                </button>
            </div>
        </>
    );
}
