<?php

declare(strict_types=1);

use App\Models\Setting;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiText;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Workstream C: people type ি/ী and ু/ূ interchangeably ("ডেলিভারি" / "ডেলিভারী").
 * The fold exists ONLY for matching the curated vocabulary. The customer's own
 * words are never rewritten, because the signs change meaning in some words
 * ("কি" whether / "কী" what, "দিন" day / "দীন" poor). A lint test makes sure no two
 * different topics can ever be merged by the fold.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function banglaSay(string $message): string
{
    test()->flushSession();

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

it('folds only for matching and leaves the typed message alone', function () {
    expect(InternalAiText::foldBengali('ডেলিভারী কূল দীন'))->toBe('ডেলিভারি কুল দিন')
        ->and(app(InternalAiLanguage::class)->normalize('কী ডেলিভারী'))->toBe('কী ডেলিভারী')
        ->and(InternalAiText::foldBengali('delivery charge'))->toBe('delivery charge')
        // a Bengali sign other than the two folded ones is never touched
        ->and(InternalAiText::foldBengali('চাঁদ ঢাকা'))->toBe('চাঁদ ঢাকা');
});

it('keeps the byte length, so a match offset is valid in the typed text', function () {
    $typed = 'আমার ডেলিভারী কতদিন লাগবে মূল্য';

    expect(strlen(InternalAiText::foldBengali($typed)))->toBe(strlen($typed));
});

it('answers the same delivery question whichever vowel sign was typed', function (string $variantA, string $variantB) {
    $a = banglaSay($variantA);
    $b = banglaSay($variantB);

    expect($a)->toContain('শিপিং পলিসি')
        ->and($b)->toContain('শিপিং পলিসি')
        ->and($a)->toBe($b);
})->with([
    'ডেলিভারি/ডেলিভারী' => ['ডেলিভারি কতদিন লাগে', 'ডেলিভারী কতদিন লাগে'],
]);

it('treats কি and কী as the different words they are', function () {
    // Both are accepted in a question, but neither is rewritten into the other in the stored text.
    expect(app(InternalAiLanguage::class)->normalize('আছে কি'))->not->toBe(app(InternalAiLanguage::class)->normalize('আছে কী'));
});

it('LINT: no two different topics collide once the vowel signs are folded', function () {
    $library = app(InternalAiVocabularyLibrary::class);
    $byFolded = [];

    foreach ($library->inventory() as $set) {
        foreach ($set as $expression => $meta) {
            if (preg_match('/\p{Bengali}/u', (string) $expression) !== 1) {
                continue;
            }

            $byFolded[InternalAiText::foldBengali((string) $expression)][(string) $expression] = $meta['group'];
        }
    }

    $collisions = [];

    foreach ($byFolded as $folded => $members) {
        if (count($members) > 1 && count(array_unique($members)) > 1) {
            $collisions[] = $folded.' => '.json_encode($members, JSON_UNESCAPED_UNICODE);
        }
    }

    expect($collisions)->toBe([]);
});
