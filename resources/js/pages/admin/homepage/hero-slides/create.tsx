import { Head, Link, useForm } from '@inertiajs/react';
import { AnimatePresence } from 'framer-motion';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { AdminReveal } from '@/components/admin/admin-motion';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ImageUpload } from '@/components/ui/image-upload';
import { Input } from '@/components/ui/input';
import { MediaUpload } from '@/components/ui/media-upload';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useRowKeys } from '@/hooks/use-row-keys';
import { VIDEO_HOW_TO } from '@/lib/upload-recommendations';
import { maxLength, required, validate } from '@/lib/validate';
import { useAutoVideoPoster } from '@/lib/video-frame';

/** The hero banner's stat strip is a fixed 3-column row — more wouldn't fit. */
const MAX_STATS = 3;

type Props = {
    /** The admin's hero slide video limit, in MB (Admin › Settings). Mirrors VideoUploadLimits::heroSlides(). */
    max_video_mb: number;
};

export default function HeroSlideCreate({ max_video_mb }: Props) {
    const { data, setData, post, processing, errors, setError, clearErrors } =
        useForm({
            title: '',
            eyebrow: '',
            description: '',
            image: null as File | null,
            poster: null as File | string | null,
            primary_cta_label: '',
            primary_cta_href: '',
            is_active: true,
            sort_order: '0',
            stats: [] as { label: string; value: string }[],
        });

    // DISC-107: a video slide without a poster gets one from its own frame.
    const capturingPoster = useAutoVideoPoster(
        data.image,
        data.poster,
        (file) => setData('poster', file),
    );

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        clearErrors();

        const clientErrors: Record<string, string> = {
            ...validate(data, {
                title: [required(), maxLength(100)],
                eyebrow: [maxLength(50)],
                description: [maxLength(200)],
                primary_cta_label: [maxLength(40)],
                image: [required('The slide image or video is required.')],
            }),
        };

        data.stats.forEach((stat, index) => {
            if (!stat.label.trim()) {
                clientErrors[`stats.${index}.label`] = 'Label is required.';
            }

            if (!stat.value.trim()) {
                clientErrors[`stats.${index}.value`] = 'Value is required.';
            }
        });

        if (Object.keys(clientErrors).length > 0) {
            setError(clientErrors);

            return;
        }

        post(route('admin.hero-slides.store'), {
            // Keeps "stats" array items correctly indexed (stats[0][label], stats[1][label], ...)
            // since the image is required here, this request always goes as multipart/form-data.
            queryStringArrayFormat: 'indices',
        });
    };

    const addStat = () => {
        if (data.stats.length >= MAX_STATS) {
            return;
        }

        setData('stats', [...data.stats, { label: '', value: '' }]);
    };

    const statRowKeys = useRowKeys(data.stats.length);

    const removeStat = (index: number) => {
        statRowKeys.removeKey(index);
        setData(
            'stats',
            data.stats.filter((_, i) => i !== index),
        );
        // Indices shift after removal, so stale per-index stat errors would
        // no longer point at the right row — clear them all rather than risk
        // showing an error next to the wrong stat.
        clearErrors();
    };

    const updateStat = (
        index: number,
        key: 'label' | 'value',
        value: string,
    ) => {
        const newStats = [...data.stats];
        newStats[index][key] = value;
        setData('stats', newStats);
        clearErrors(`stats.${index}.${key}`);
    };

    return (
        <>
            <Head title="Create Hero Slide — Admin" />
            <div className="space-y-5">
                <div className="flex items-center gap-4">
                    <Button
                        asChild
                        variant="ghost"
                        size="icon"
                        className="rounded-full"
                    >
                        <Link href={route('admin.hero-slides.index')}>
                            <ArrowLeft className="size-5" />
                        </Link>
                    </Button>
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900">
                            Add Hero Slide
                        </h1>
                        <p className="text-sm text-slate-600">
                            Create a new banner for the homepage slider.
                        </p>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="space-y-5">
                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
                        <div className="space-y-5">
                            <Card>
                                <CardHeader className="border-b border-slate-100">
                                    <CardTitle className="text-base font-semibold">
                                        Content
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 pt-3">
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <Input
                                            label="Eyebrow"
                                            value={data.eyebrow}
                                            onChange={(e) => {
                                                setData(
                                                    'eyebrow',
                                                    e.target.value,
                                                );
                                                clearErrors('eyebrow');
                                            }}
                                            placeholder="e.g. New Arrivals"
                                            error={errors.eyebrow}
                                            maxLength={50}
                                            showCount
                                            hint={`${data.eyebrow.length}/50`}
                                        />
                                        <Input
                                            label="Title"
                                            value={data.title}
                                            onChange={(e) => {
                                                setData(
                                                    'title',
                                                    e.target.value,
                                                );
                                                clearErrors('title');
                                            }}
                                            placeholder="Main headline"
                                            error={errors.title}
                                            required
                                            maxLength={100}
                                            showCount
                                            hint={`${data.title.length}/100`}
                                        />
                                    </div>
                                    <Textarea
                                        label="Description"
                                        value={data.description}
                                        onChange={(e) => {
                                            setData(
                                                'description',
                                                e.target.value,
                                            );
                                            clearErrors('description');
                                        }}
                                        placeholder="Supporting text"
                                        error={errors.description}
                                        rows={4}
                                        maxLength={200}
                                        showCount
                                        hint={`${data.description.length}/200`}
                                    />
                                    <div className="space-y-2">
                                        <p className="text-sm font-medium text-text-primary">
                                            Slide Image or Video *
                                        </p>
                                        <MediaUpload
                                            value={data.image}
                                            onChange={(file) => {
                                                setData('image', file);
                                                clearErrors('image');
                                            }}
                                            error={errors.image}
                                            hint={`Image: 1920×1080px (16:9) landscape, minimum 1600×800px, under 100 KB, any photo format (saved as WebP). Video: 1280×720px (16:9) at most, MP4 (H.264) format, ${max_video_mb} MB at most, no audio needed since it autoplays muted on loop — keep clips short (5–10s). ${VIDEO_HOW_TO} The media fills the full-width hero and crops to this ratio on smaller screens.`}
                                            maxVideoSizeMb={max_video_mb}
                                            previewClassName="h-56"
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <p className="text-sm font-medium text-text-primary">
                                            Poster image (video slides)
                                        </p>
                                        <p className="text-xs text-slate-600">
                                            A still from the video, shown
                                            straight away while the video loads,
                                            so phones see the slide sooner. Only
                                            used when the slide is a video. Made
                                            automatically from the frame 1
                                            second into the video when none is
                                            uploaded; upload your own to replace
                                            it.
                                        </p>
                                        {capturingPoster && (
                                            <p className="text-xs text-slate-600">
                                                Making the poster from the
                                                video…
                                            </p>
                                        )}
                                        <ImageUpload
                                            value={data.poster}
                                            onChange={(file) => {
                                                setData('poster', file);
                                                clearErrors('poster');
                                            }}
                                            error={errors.poster}
                                            hint="Same size and crop as the video (16:9, e.g. 1280×720 px). JPG, PNG or WebP, 5 MB at most; it is converted to WebP automatically."
                                            maxSizeMb={5}
                                            previewClassName="h-40"
                                        />
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        <div className="space-y-5">
                            <Card>
                                <CardHeader className="border-b border-slate-100">
                                    <CardTitle className="text-base font-semibold">
                                        Call to Action
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 pt-3">
                                    <div className="grid gap-3">
                                        <Input
                                            label="Label"
                                            value={data.primary_cta_label}
                                            onChange={(e) =>
                                                setData(
                                                    'primary_cta_label',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="e.g. Shop Now"
                                            error={errors.primary_cta_label}
                                            maxLength={40}
                                            showCount
                                        />
                                        <Input
                                            label="Link"
                                            value={data.primary_cta_href}
                                            onChange={(e) =>
                                                setData(
                                                    'primary_cta_href',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="/category/..."
                                            maxLength={255}
                                            showCount
                                        />
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="flex flex-row items-center justify-between border-b border-slate-100">
                                    <CardTitle className="text-base font-semibold">
                                        Stats / Features
                                    </CardTitle>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={addStat}
                                        disabled={
                                            data.stats.length >= MAX_STATS
                                        }
                                    >
                                        <Plus className="mr-1 size-3.5" /> Add
                                        Stat
                                    </Button>
                                </CardHeader>
                                <CardContent className="space-y-4 pt-3">
                                    <AnimatePresence initial={false}>
                                        {data.stats.map((stat, index) => (
                                            <AdminReveal
                                                key={statRowKeys.keys[index]}
                                            >
                                                <div className="flex items-start gap-2">
                                                    <div className="flex-1">
                                                        <Input
                                                            value={stat.label}
                                                            onChange={(e) =>
                                                                updateStat(
                                                                    index,
                                                                    'label',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder="Label (e.g. Delivery)"
                                                            maxLength={30}
                                                            showCount
                                                            error={
                                                                errors[
                                                                    `stats.${index}.label`
                                                                ]
                                                            }
                                                        />
                                                    </div>
                                                    <div className="flex-1">
                                                        <Input
                                                            value={stat.value}
                                                            onChange={(e) =>
                                                                updateStat(
                                                                    index,
                                                                    'value',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder="Value (e.g. 24h)"
                                                            maxLength={30}
                                                            showCount
                                                            error={
                                                                errors[
                                                                    `stats.${index}.value`
                                                                ]
                                                            }
                                                        />
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="shrink-0 text-red-400"
                                                        onClick={() =>
                                                            removeStat(index)
                                                        }
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </div>
                                            </AdminReveal>
                                        ))}
                                    </AnimatePresence>
                                    {data.stats.length === 0 && (
                                        <p className="py-4 text-center text-xs text-slate-600 italic">
                                            No stats added. The hero banner
                                            shows up to {MAX_STATS}.
                                        </p>
                                    )}
                                    <p className="text-right text-xs text-slate-600">
                                        {data.stats.length}/{MAX_STATS} stats —
                                        the hero banner only has room for{' '}
                                        {MAX_STATS}.
                                    </p>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="border-b border-slate-100">
                                    <CardTitle className="text-base font-semibold">
                                        Settings
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 pt-3">
                                    <div className="flex items-center justify-between">
                                        <label className="text-sm font-medium text-slate-700">
                                            Active
                                        </label>
                                        <Switch
                                            checked={data.is_active}
                                            onCheckedChange={(checked) =>
                                                setData('is_active', checked)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <label className="text-sm font-medium text-slate-700">
                                            Sort Order
                                        </label>
                                        <Input
                                            max={9999}
                                            min={-9999}
                                            type="number"
                                            value={data.sort_order}
                                            onChange={(e) => {
                                                setData(
                                                    'sort_order',
                                                    e.target.value,
                                                );
                                                clearErrors('sort_order');
                                            }}
                                            error={errors.sort_order}
                                        />
                                    </div>
                                </CardContent>
                            </Card>
                        </div>
                    </div>

                    <div className="flex items-center gap-3">
                        <Button
                            type="submit"
                            disabled={processing}
                            className="px-8"
                        >
                            <Plus className="mr-2 size-4" />
                            {processing ? 'Creating...' : 'Create Hero Slide'}
                        </Button>
                        <Button
                            asChild
                            variant="ghost"
                            className="text-slate-600"
                        >
                            <Link href={route('admin.hero-slides.index')}>
                                Cancel
                            </Link>
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
