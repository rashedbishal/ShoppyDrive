import { useEffect, useRef, useState } from 'react';
import { isVideoUrl } from '@/lib/utils';

/**
 * DISC-107: video thumbnails are made in the admin's browser, because the
 * server (Hostinger shared hosting) has no ffmpeg. The frame at 1 second
 * skips the dark or blurred opening many clips start with; a shorter clip
 * uses its first frame.
 */
const CAPTURE_AT_SECONDS = 1;

/** Wide enough for a full-width hero; the server makes the smaller copies. */
const MAX_THUMBNAIL_WIDTH = 1280;

/** A video the browser can't read never leaves the form waiting. */
const CAPTURE_TIMEOUT_MS = 20_000;

const THUMBNAIL_QUALITY = 0.8;

/** Whether a media item (a new upload or a stored path) is a video. */
export function isVideoItem(item: File | string | null | undefined): boolean {
    if (!item) {
        return false;
    }

    return typeof item === 'string'
        ? isVideoUrl(item)
        : item.type.startsWith('video/');
}

function thumbnailName(source: File | string): string {
    const name =
        typeof source === 'string'
            ? (source.split('/').pop() ?? 'video')
            : source.name;

    return `${name.replace(/\.[^.]+$/, '') || 'video'}-thumbnail`;
}

/**
 * A still image of the video, as a file ready to upload; null when the
 * browser can't decode the video or the frame can't be read in time.
 */
export function captureVideoFrame(source: File | string): Promise<File | null> {
    return new Promise((resolve) => {
        const url =
            typeof source === 'string' ? source : URL.createObjectURL(source);
        const video = document.createElement('video');
        let settled = false;

        const finish = (file: File | null): void => {
            if (settled) {
                return;
            }

            settled = true;
            window.clearTimeout(timer);
            video.removeAttribute('src');
            video.load();

            if (typeof source !== 'string') {
                URL.revokeObjectURL(url);
            }

            resolve(file);
        };

        const timer = window.setTimeout(() => finish(null), CAPTURE_TIMEOUT_MS);

        const draw = (): void => {
            const scale = Math.min(1, MAX_THUMBNAIL_WIDTH / video.videoWidth);
            const width = Math.round(video.videoWidth * scale);
            const height = Math.round(video.videoHeight * scale);
            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d');

            if (!context || width === 0 || height === 0) {
                finish(null);

                return;
            }

            canvas.width = width;
            canvas.height = height;
            context.drawImage(video, 0, 0, width, height);

            try {
                canvas.toBlob(
                    (blob) => {
                        if (!blob) {
                            finish(null);

                            return;
                        }

                        // A browser that can't write WebP falls back to PNG;
                        // the server converts either to WebP.
                        const extension =
                            blob.type === 'image/webp' ? 'webp' : 'png';

                        finish(
                            new File(
                                [blob],
                                `${thumbnailName(source)}.${extension}`,
                                { type: blob.type || 'image/png' },
                            ),
                        );
                    },
                    'image/webp',
                    THUMBNAIL_QUALITY,
                );
            } catch {
                // A video from another site can't be read back (tainted canvas).
                finish(null);
            }
        };

        video.muted = true;
        video.playsInline = true;
        video.preload = 'auto';
        video.addEventListener('error', () => finish(null), { once: true });
        video.addEventListener(
            'loadedmetadata',
            () => {
                if (
                    Number.isFinite(video.duration) &&
                    video.duration > CAPTURE_AT_SECONDS
                ) {
                    video.addEventListener('seeked', draw, { once: true });
                    video.currentTime = CAPTURE_AT_SECONDS;

                    return;
                }

                if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
                    draw();
                } else {
                    video.addEventListener('loadeddata', draw, { once: true });
                }
            },
            { once: true },
        );
        video.src = url;
    });
}

/**
 * Identifies a file by what it is rather than by object identity: Inertia's
 * useForm deep-copies the form (File objects included) on every
 * setData(key, value), so the same upload comes back as a new object (with
 * the same name, size and type, but not the same lastModified).
 */
export function mediaSourceKey(source: File | string): string {
    return typeof source === 'string'
        ? `url:${source}`
        : `file:${source.name}|${source.size}|${source.type}`;
}

/**
 * Fills in a video's poster automatically when it has none (hero slides):
 * a new video, or one saved before thumbnails were made automatically.
 * A poster this hook made, or the one the form opened with, is replaced
 * when the video itself is replaced; a poster the admin uploaded is kept.
 * Returns whether a frame is being captured.
 */
export function useAutoVideoPoster(
    video: File | string | null,
    poster: File | string | null,
    onCapture: (poster: File) => void,
): boolean {
    const [capturing, setCapturing] = useState(false);
    const initialVideoKey = useRef(
        video === null ? null : mediaSourceKey(video),
    );
    /** Poster key -> the video key it was captured from. */
    const generatedFor = useRef(new Map<string, string>());
    /** Videos being captured, or whose capture failed (never retried in a loop). */
    const attempted = useRef(new Set<string>());
    const onCaptureRef = useRef(onCapture);

    useEffect(() => {
        onCaptureRef.current = onCapture;
    });

    useEffect(() => {
        if (!video || !isVideoItem(video)) {
            return;
        }

        const videoKey = mediaSourceKey(video);

        if (attempted.current.has(videoKey)) {
            return;
        }

        const madeFrom =
            poster instanceof File
                ? generatedFor.current.get(mediaSourceKey(poster))
                : undefined;
        const posterIsStale =
            poster === null ||
            (madeFrom !== undefined && madeFrom !== videoKey) ||
            (typeof poster === 'string' &&
                videoKey !== initialVideoKey.current);

        if (!posterIsStale) {
            return;
        }

        attempted.current.add(videoKey);
        setCapturing(true);

        void captureVideoFrame(video).then((file) => {
            setCapturing(false);

            if (file) {
                attempted.current.delete(videoKey);
                generatedFor.current.set(mediaSourceKey(file), videoKey);
                onCaptureRef.current(file);
            }
        });
    }, [video, poster]);

    return capturing;
}
