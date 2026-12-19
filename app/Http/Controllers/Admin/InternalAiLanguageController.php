<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiService;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Services\InternalAi\InternalAiVocabulary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > AI Assistant > Internal AI language: the messages the Internal AI
 * could not answer, and the wording the owner approves. Each list is edited
 * as lines of "what the customer writes = what it means".
 */
class InternalAiLanguageController extends Controller
{
    private const LISTS = ['synonyms', 'corrections', 'examples'];

    public function __construct(
        private readonly InternalAiVocabulary $vocabulary,
        private readonly InternalAiLanguage $language,
        private readonly InternalAiUnknownLog $unknown,
        private readonly InternalAiUnderstanding $understanding,
    ) {}

    public function index(): Response
    {
        $data = $this->vocabulary->all();
        $lines = fn (array $map): string => collect($map)->map(fn (string $to, int|string $from): string => "{$from} = {$to}")->implode("\n");
        $replies = [];

        foreach (array_keys(InternalAiVocabulary::REPLIES) as $key) {
            $replies[$key] = ['en' => $data['replies'][$key]['en'] ?? '', 'bn' => $data['replies'][$key]['bn'] ?? '', 'bl' => $data['replies'][$key]['bl'] ?? ''];
        }

        return Inertia::render('admin/settings/internal-ai-language', [
            'synonyms' => $lines($data['synonyms']),
            'corrections' => $lines($data['corrections']),
            'examples' => $lines($data['examples']),
            'replies' => $replies,
            'replyLabels' => InternalAiVocabulary::REPLIES,
            'intents' => InternalAiVocabulary::INTENTS,
            'unknown' => collect($this->unknown->entries())->map(function (array $entry, string $id): array {
                $analysis = $this->understanding->analyse($entry['message']);

                return $entry + [
                    'id' => $id,
                    'suspected_intent' => $analysis['primary'],
                    'confidence' => $analysis['confidence'],
                    'understood_as' => $analysis['text'] !== $entry['message'] ? $analysis['text'] : null,
                ];
            })->values()->all(),
        ]);
    }

    /** Tries a message against wording that is not saved yet and shows what the assistant would say. */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:200'],
            'synonyms' => ['nullable', 'string', 'max:10000'],
            'corrections' => ['nullable', 'string', 'max:10000'],
            'examples' => ['nullable', 'string', 'max:10000'],
        ]);
        $draft = ['replies' => $this->vocabulary->all()['replies']];

        foreach (self::LISTS as $list) {
            $draft[$list] = $this->parse($list, (string) ($validated[$list] ?? ''));
        }

        $text = $this->language->normalize($validated['message']);

        return response()->json($this->unknown->paused(fn (): array => $this->vocabulary->previewing($draft, function () use ($validated, $text): array {
            $analysis = $this->understanding->analyse($text);
            $store = new Store('preview', new ArraySessionHandler(5));
            $reply = app(InternalAiService::class)->respond($validated['message'], null, $store)['reply'];

            return [
                'language' => $this->language->detect($text),
                'intent' => $analysis['primary'],
                'confidence' => $analysis['confidence'],
                'act' => $analysis['act'],
                'mode' => $analysis['mode'],
                'decision' => $analysis['decision'],
                'understood_as' => $analysis['text'],
                'corrected' => (object) $analysis['corrected'],
                'reply' => $reply,
            ];
        })));
    }

    public function dismiss(Request $request, string $id): RedirectResponse
    {
        $this->unknown->dismiss($id);
        $this->log($request, 'rejected one unanswered Internal AI message.');

        return redirect()->route('admin.settings.ai-assistant.language.index');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'synonyms' => ['nullable', 'string', 'max:10000'],
            'corrections' => ['nullable', 'string', 'max:10000'],
            'examples' => ['nullable', 'string', 'max:10000'],
            'replies' => ['nullable', 'array:'.implode(',', array_keys(InternalAiVocabulary::REPLIES))],
            'replies.*.en' => ['nullable', 'string', 'max:500'],
            'replies.*.bn' => ['nullable', 'string', 'max:500'],
            'replies.*.bl' => ['nullable', 'string', 'max:500'],
        ]);
        $value = ['replies' => []];

        foreach (self::LISTS as $list) {
            $value[$list] = $this->parse($list, (string) ($validated[$list] ?? ''));
        }

        foreach ($validated['replies'] ?? [] as $key => $texts) {
            $value['replies'][$key] = array_filter(array_map(fn (?string $text): string => trim((string) $text), $texts));
        }

        Setting::updateOrCreate(['key' => InternalAiVocabulary::SETTING_KEY], ['value' => $value, 'group' => 'ai_assistant']);
        $this->log($request, 'updated the Internal AI wording.');

        return redirect()->route('admin.settings.ai-assistant.language.index')->with('success', 'Internal AI wording saved.');
    }

    public function clearUnknown(Request $request): RedirectResponse
    {
        $this->unknown->clear();
        $this->log($request, 'cleared the Internal AI unanswered messages.');

        return redirect()->route('admin.settings.ai-assistant.language.index')->with('success', 'Unanswered messages cleared.');
    }

    /** @return array<string, string> */
    private function parse(string $list, string $text): array
    {
        $entries = [];
        $errors = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            [$from, $to] = array_map(fn (string $part): string => $this->language->normalize($part), array_pad(explode('=', $line, 2), 2, ''));
            $problem = $to === '' ? 'Write it as "customer wording = meaning".' : $this->vocabulary->rejection($from, $list === 'examples');

            if ($problem === null) {
                $problem = $list === 'examples'
                    ? (array_key_exists($to, InternalAiVocabulary::INTENTS) ? null : 'The meaning must be one of: '.implode(', ', array_keys(InternalAiVocabulary::INTENTS)).'.')
                    : $this->vocabulary->rejection($to);
            }

            if ($problem !== null) {
                $errors[] = 'Line '.($index + 1).": {$problem}";
            } else {
                $entries[$from] = $to;
            }
        }

        if (count($entries) > InternalAiVocabulary::MAX_ENTRIES) {
            $errors[] = 'At most '.InternalAiVocabulary::MAX_ENTRIES.' lines.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([$list => implode(' ', array_slice($errors, 0, 5))]);
        }

        return $entries;
    }

    private function log(Request $request, string $what): void
    {
        $admin = $request->user('admin');

        activity('admin')->causedBy($admin)->event('updated')->log("Admin {$admin->name} ({$admin->email}) {$what}");
    }
}
