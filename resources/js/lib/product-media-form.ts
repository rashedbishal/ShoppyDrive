import { isVideoUrl } from '@/lib/utils';

type MediaItem = File | string;

type ProductMediaFormState = {
    images: MediaItem[];
    media_tags: (string | null)[];
    /** DISC-98: alt text per item, by position like media_tags ('' = none). */
    media_alts: string[];
    /**
     * DISC-107: thumbnail per video, by position like media_tags: a new file,
     * the stored URL (kept as it is), or null for none.
     */
    media_posters: (File | string | null)[];
    /**
     * DISC-157: sound per video, by position like media_tags: true = muted
     * (starts by itself silently), false = plays with sound when tapped.
     * New items start with sound; images ignore it.
     */
    media_muted: boolean[];
    primary_image_index: number | null;
    hover_image_index: number | null;
};

const isVideo = (item: MediaItem): boolean =>
    typeof item === 'string'
        ? isVideoUrl(item)
        : item.type.startsWith('video/');

/** Position of the media flagged as primary/hover when a form opens, or null. */
export function mediaFlagIndex<
    Key extends string,
    Item extends Record<Key, boolean>,
>(media: Item[], flag: Key): number | null {
    const index = media.findIndex((item) => item[flag]);

    return index === -1 ? null : index;
}

/**
 * Carries each item's tag, alt text, video thumbnail, sound setting and default/hover selection over to a new image
 * list. They're stored by position, so they follow the item itself when
 * others are added or removed. A removed default passes to the first image.
 */
export function remapProductMedia(
    previous: ProductMediaFormState,
    images: MediaItem[],
): ProductMediaFormState {
    const newIndexOf = (index: number | null): number =>
        index === null ? -1 : images.indexOf(previous.images[index]);

    const keptPrimary = newIndexOf(previous.primary_image_index ?? 0);
    const firstImage = images.findIndex((item) => !isVideo(item));
    const primary = keptPrimary !== -1 ? keptPrimary : Math.max(firstImage, 0);
    const hover = newIndexOf(previous.hover_image_index);

    return {
        images,
        media_tags: images.map((item) => {
            const previousIndex = previous.images.indexOf(item);

            return previousIndex === -1
                ? null
                : (previous.media_tags[previousIndex] ?? null);
        }),
        media_alts: images.map((item) => {
            const previousIndex = previous.images.indexOf(item);

            return previousIndex === -1
                ? ''
                : (previous.media_alts[previousIndex] ?? '');
        }),
        media_posters: images.map((item) => {
            const previousIndex = previous.images.indexOf(item);

            return previousIndex === -1
                ? null
                : (previous.media_posters[previousIndex] ?? null);
        }),
        media_muted: images.map((item) => {
            const previousIndex = previous.images.indexOf(item);

            return previousIndex === -1
                ? false
                : (previous.media_muted[previousIndex] ?? false);
        }),
        primary_image_index: images.length > 0 ? primary : null,
        hover_image_index: hover === -1 || hover === primary ? null : hover,
    };
}

/**
 * DISC-158: a cropped picture takes the place of the one it was cut from.
 * Only the item changes: its tag, alt text and default/hover selection are
 * stored by position, so they stay with it.
 */
export function replaceProductMediaItem(
    previous: ProductMediaFormState,
    index: number,
    replacement: File,
): Pick<ProductMediaFormState, 'images'> {
    return {
        images: previous.images.map((item, position) =>
            position === index ? replacement : item,
        ),
    };
}
