/**
 * PERF-HERO (mobile LCP): whether the homepage hero should prefer light media.
 *
 * On a small screen, with Save-Data on, or on a slow connection, a hero
 * video costs far more than it gives: the five live slides weigh about
 * 4.9 MB and the first video's first frame was the page's late LCP. In that
 * case a video slide with a poster shows just the poster (a still image the
 * server already preloads for the first slide), and autoplay only rotates
 * slides that need no video download. Desktop keeps the video.
 *
 * Read once on mount; a later resize does not swap media mid-visit.
 */
export function prefersLightHeroMedia(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    const connection = (
        navigator as Navigator & {
            connection?: { saveData?: boolean; effectiveType?: string };
        }
    ).connection;

    if (connection?.saveData) {
        return true;
    }

    if (
        connection?.effectiveType &&
        ['slow-2g', '2g', '3g'].includes(connection.effectiveType)
    ) {
        return true;
    }

    return window.matchMedia('(max-width: 639px)').matches;
}

type HeroMediaSlide = { image: string; poster: string | null };

/** In light mode, a video slide with a poster is drawn as just the poster. */
export function showsPosterOnly(
    slide: HeroMediaSlide,
    isVideo: boolean,
    light: boolean,
): boolean {
    return light && isVideo && !!slide.poster;
}
