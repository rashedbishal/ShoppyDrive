/**
 * Advisory wording for admin upload fields. These are recommendations that
 * keep pages fast, not limits: the server-side rules for each field are the
 * only thing enforced.
 */

/** Recommended image file size, in KB. */
export const RECOMMENDED_IMAGE_MAX_KB = 100;

/**
 * Recommended video formats and size. Product videos are refused above
 * `maxMb`, the admin's limit from Admin › Settings (VideoUploadLimits).
 */
export function recommendedVideo(maxMb: number): string {
    return `MP4 (H.264) format, 720p or smaller, up to ${maxMb} MB`;
}

/** DISC-71: how an admin with no video tools makes a web-sized video. Mirrors WebVideo::HOW_TO_FIX. */
export const VIDEO_HOW_TO =
    'To make one: open the video in the free HandBrake app, choose the "Fast 720p30" preset, tick "Web Optimized", remove the audio track if the video does not need sound, and save.';

/** e.g. imageRecommendation('1280 × 720 px (16:9)'). DISC-159: any photo format is accepted and saved as WebP. */
export function imageRecommendation(dimensions: string): string {
    return `Recommended: ${dimensions}, under ${RECOMMENDED_IMAGE_MAX_KB} KB. Any photo format is fine; it's saved as WebP.`;
}
