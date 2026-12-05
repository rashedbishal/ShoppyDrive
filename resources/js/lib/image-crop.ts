import type { PixelArea } from '@/lib/admin-image-format';
import { canvasToFile, drawScaled } from '@/lib/admin-image-format';

/**
 * DISC-158: the admin crops product photos to 4:3 in the browser, so only the
 * cropped picture is uploaded; the server then saves it as WebP (DISC-159).
 */

/** Width ÷ height of the storefront's product photo frames (cards and the product page). */
export const PRODUCT_PHOTO_ASPECT = 4 / 3;

/** A still the crop window can work on: not a video, a GIF (cropping would stop its animation) or the placeholder. */
export function isCroppableImage(item: File | string): boolean {
    if (typeof item === 'string') {
        const path = item.split('?')[0].toLowerCase();

        return (
            path !== '/placeholder.svg' &&
            !/\.(gif|svg|mp4|webm|ogg|mov)$/.test(path)
        );
    }

    return item.type.startsWith('image/') && item.type !== 'image/gif';
}

/** The file name a picture is uploaded under once cropped. */
export function croppedFileName(item: File | string): string {
    const name =
        typeof item === 'string'
            ? (item.split('?')[0].split('/').pop() ?? '')
            : item.name;

    return name || 'photo.jpg';
}

/**
 * `area` (in the picture's own pixels, as the crop window reports it) of a
 * picked file or a stored "/storage/..." picture, as a JPEG (PNG when
 * transparent), longest side at most 2400 px.
 *
 * @throws Error with a message for the admin when the picture can't be read.
 */
export async function cropImage(
    item: File | string,
    area: PixelArea,
): Promise<File> {
    try {
        const blob =
            typeof item === 'string'
                ? await fetch(item, { credentials: 'same-origin' }).then(
                      (response) => {
                          if (!response.ok) {
                              throw new Error(String(response.status));
                          }

                          return response.blob();
                      },
                  )
                : item;
        const bitmap = await createImageBitmap(blob);

        try {
            return await canvasToFile(
                drawScaled(bitmap, bitmap.width, bitmap.height, area),
                croppedFileName(item),
            );
        } finally {
            bitmap.close();
        }
    } catch {
        throw new Error(
            "This picture couldn't be cropped. Please try again, or upload it again.",
        );
    }
}
