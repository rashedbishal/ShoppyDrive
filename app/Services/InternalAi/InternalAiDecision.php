<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Decides what to do with a message from several independent signals, not
 * from one score. The signals are evidence labels (how the intent was found,
 * what grammar the sentence has, how much the message names, how much of it
 * had to be guessed at), and none of them is a probability. When the
 * evidence is thin the answer is to ask, never to guess.
 */
final class InternalAiDecision
{
    public const ANSWER = 'answer';

    /** Ask what was meant. */
    public const CLARIFY = 'clarify';

    /** Say it was noted, and look nothing up. */
    public const ACKNOWLEDGE = 'acknowledge';

    /** Not something this assistant does. */
    public const DECLINE = 'decline';

    /** Intents a sentence about the past, the future or a condition may not trigger. */
    private const NOT_TRIGGERED_BY_TELLING = [null, 'recommend', 'availability', 'details', 'related', ...InternalAiUnderstanding::ACTION_INTENTS];

    /**
     * @param  array{intent: ?string, source: string, mode: string, entities: int, corrections: int, anchored?: bool, ambiguous?: string}  $signals
     */
    public static function decide(array $signals): string
    {
        // Telling is not asking: it already happened, it did not, it is put off, or it depends.
        if (in_array($signals['mode'], ['past', 'negation', 'future', 'conditional'], true) && in_array($signals['intent'], self::NOT_TRIGGERED_BY_TELLING, true)) {
            return self::ACKNOWLEDGE;
        }

        if ($signals['intent'] === null && $signals['entities'] === 0 && ! isset($signals['ambiguous'])) {
            return self::DECLINE;
        }

        // An intent that was only inferred from a message whose words were guessed
        // at, with nothing in it that names a product, a budget or a place, whether or not it was spelt right.
        if ($signals['intent'] === null && isset($signals['ambiguous'])) {
            return self::CLARIFY;
        }

        if (in_array($signals['source'], ['inferred', 'loose'], true) && $signals['corrections'] >= 2 && $signals['entities'] === 0 && ! ($signals['anchored'] ?? false)) {
            return self::CLARIFY;
        }

        return self::ANSWER;
    }
}
