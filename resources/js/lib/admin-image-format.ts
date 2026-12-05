/**
 * DISC-159: admin image uploads in any common photo format. The server
 * stores every admin image as WebP (ImageOptimizer, alwaysWebp) and reads
 * JPEG, PNG, WebP, GIF, AVIF and BMP itself. iPhone photos (HEIC/HEIF) and
 * TIFF can't be read by the server's image library, so the admin's browser
 * turns them into a JPEG (a PNG if the picture has transparent parts)
 * before upload; the server then makes that a WebP like any other upload.
 * The two decoders load only when such a file is picked, so no other page
 * downloads them.
 */

/** Image types the server reads itself; mirrors RasterImageOrUrl / ProductRequest. */
export const ADMIN_IMAGE_TYPES = [
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/gif',
    'image/avif',
    'image/bmp',
    'image/x-ms-bmp',
];

/** For a file input: every image, plus HEIC/TIFF by extension (some systems give them no image type). */
export const ADMIN_IMAGE_ACCEPT = 'image/*,.heic,.heif,.tif,.tiff';

/**
 * A converted picture never needs more than this: the server shrinks
 * product photos to 1600 px and hero slides/banners to 2400 px anyway
 * (ImageOptimizer::WIDE_MAX_SIDE), so the stored result is the same and the
 * upload stays small.
 */
const CONVERTED_LONGEST_SIDE = 2400;

const JPEG_QUALITY = 0.92;

type BrowserConvertedKind = 'heic' | 'tiff';

function extensionOf(file: File): string {
    return file.name.split('.').pop()?.toLowerCase() ?? '';
}

function browserConvertedKind(file: File): BrowserConvertedKind | null {
    const type = file.type.toLowerCase();
    const extension = extensionOf(file);

    if (
        type.startsWith('image/heic') ||
        type.startsWith('image/heif') ||
        extension === 'heic' ||
        extension === 'heif'
    ) {
        return 'heic';
    }

    if (type === 'image/tiff' || extension === 'tif' || extension === 'tiff') {
        return 'tiff';
    }

    return null;
}

/** Whether a picked file is an image an admin upload accepts (directly, or after conversion here). */
export function isAdminImageFile(
    file: File,
    allowedTypes: string[] = ADMIN_IMAGE_TYPES,
): boolean {
    return (
        allowedTypes.includes(file.type) || browserConvertedKind(file) !== null
    );
}

/** Whether this file will be converted in the browser before upload. */
export function needsBrowserConversion(file: File): boolean {
    return browserConvertedKind(file) !== null;
}

/**
 * The file to upload: a HEIC or TIFF converted to JPEG/PNG (longest side at
 * most CONVERTED_LONGEST_SIDE); anything else unchanged.
 *
 * @throws Error with a message for the admin when the picture can't be read.
 */
export async function prepareAdminImage(file: File): Promise<File> {
    const kind = browserConvertedKind(file);

    if (kind === null) {
        return file;
    }

    try {
        const canvas =
            kind === 'heic'
                ? await heicToCanvas(file)
                : await tiffToCanvas(file);

        return await canvasToFile(canvas, file.name);
    } catch {
        throw new Error(
            `"${file.name}" couldn't be converted. Please save it as JPG or PNG and try again.`,
        );
    }
}

async function heicToCanvas(file: File): Promise<HTMLCanvasElement> {
    const { default: heic2any } = await import('heic2any');
    const converted = await heic2any({ blob: file, toType: 'image/png' });
    const bitmap = await createImageBitmap(
        Array.isArray(converted) ? converted[0] : converted,
    );

    try {
        return drawScaled(bitmap, bitmap.width, bitmap.height);
    } finally {
        bitmap.close();
    }
}

async function tiffToCanvas(file: File): Promise<HTMLCanvasElement> {
    const { default: UTIF } = await import('utif');
    const buffer = await file.arrayBuffer();
    const [page] = UTIF.decode(buffer);

    if (!page) {
        throw new Error('No image in this TIFF.');
    }

    UTIF.decodeImage(buffer, page);
    const pixels = new Uint8ClampedArray(UTIF.toRGBA8(page));
    const fullSize = document.createElement('canvas');
    fullSize.width = page.width;
    fullSize.height = page.height;
    fullSize
        .getContext('2d')
        ?.putImageData(new ImageData(pixels, page.width, page.height), 0, 0);

    return drawScaled(fullSize, page.width, page.height);
}

/** A rectangle of a picture, in its own pixels. */
export type PixelArea = { x: number; y: number; width: number; height: number };

/**
 * `area` of the picture (all of it when omitted) on a new canvas, longest
 * side at most CONVERTED_LONGEST_SIDE. DISC-158 crops through this too.
 */
export function drawScaled(
    source: CanvasImageSource,
    width: number,
    height: number,
    area: PixelArea = { x: 0, y: 0, width, height },
): HTMLCanvasElement {
    const scale = Math.min(
        1,
        CONVERTED_LONGEST_SIDE / Math.max(area.width, area.height),
    );
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(area.width * scale));
    canvas.height = Math.max(1, Math.round(area.height * scale));
    const context = canvas.getContext('2d');

    if (!context) {
        throw new Error('No canvas.');
    }

    context.drawImage(
        source,
        area.x,
        area.y,
        area.width,
        area.height,
        0,
        0,
        canvas.width,
        canvas.height,
    );

    return canvas;
}

function hasTransparency(canvas: HTMLCanvasElement): boolean {
    const data = canvas
        .getContext('2d')
        ?.getImageData(0, 0, canvas.width, canvas.height).data;

    if (!data) {
        return false;
    }

    for (let alpha = 3; alpha < data.length; alpha += 4) {
        if (data[alpha] < 255) {
            return true;
        }
    }

    return false;
}

/** The canvas as an upload: JPEG, or PNG when any of it is transparent. */
export function canvasToFile(
    canvas: HTMLCanvasElement,
    originalName: string,
): Promise<File> {
    const transparent = hasTransparency(canvas);
    const type = transparent ? 'image/png' : 'image/jpeg';
    const name = `${originalName.replace(/\.[^.]+$/, '') || 'image'}.${transparent ? 'png' : 'jpg'}`;

    return new Promise((resolve, reject) => {
        canvas.toBlob(
            (blob) =>
                blob
                    ? resolve(new File([blob], name, { type }))
                    : reject(new Error('Encoding failed.')),
            type,
            transparent ? undefined : JPEG_QUALITY,
        );
    });
}
