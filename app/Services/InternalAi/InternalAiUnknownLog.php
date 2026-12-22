<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Messages the Internal AI could not answer, for the shop owner to review.
 * Kept in a small private file: no account, session or IP is stored, contact
 * details and long numbers are removed, entries expire after 30 days and at
 * most 200 are kept. Nothing is ever learned from them automatically.
 */
class InternalAiUnknownLog
{
    private const FILE = 'internal-ai/unknown.json';

    private const MAX_ENTRIES = 200;

    private const KEEP_DAYS = 30;

    private bool $paused = false;

    /** Why the engine last said it was unsure, in this request (even when the message itself is not stored). */
    private ?string $lastReason = null;

    public function lastReason(): ?string
    {
        return $this->lastReason;
    }

    public function forgetReason(): void
    {
        $this->lastReason = null;
    }

    /** Runs $callback without recording anything (an admin trying wording out). */
    public function paused(\Closure $callback): mixed
    {
        $this->paused = true;

        try {
            return $callback();
        } finally {
            $this->paused = false;
        }
    }

    public function record(string $message, string $language, string $reason): void
    {
        $this->lastReason = $reason;
        $message = $this->paused ? null : $this->sanitise($message);

        if ($message === null) {
            return;
        }

        try {
            Cache::lock('internal-ai:unknown', 5)->block(2, function () use ($message, $language, $reason): void {
                $entries = $this->entries();
                $key = sha1($language.'|'.$message);
                $entries[$key] = [
                    'message' => $message, 'language' => $language, 'reason' => $reason,
                    'count' => ($entries[$key]['count'] ?? 0) + 1, 'last' => now()->toDateTimeString(),
                ];
                uasort($entries, fn (array $a, array $b): int => $b['last'] <=> $a['last']);
                Storage::disk('local')->put(self::FILE, (string) json_encode(array_slice($entries, 0, self::MAX_ENTRIES, true), JSON_UNESCAPED_UNICODE));
            });
        } catch (\Throwable $e) {
            // Reviewing wording is never worth failing a customer's message.
            report($e);
        }
    }

    /** @return array<string, array{message: string, language: string, reason: string, count: int, last: string}> */
    public function entries(): array
    {
        $entries = json_decode((string) Storage::disk('local')->get(self::FILE), true);
        $oldest = now()->subDays(self::KEEP_DAYS)->toDateTimeString();

        return array_filter(is_array($entries) ? $entries : [], fn (array $entry): bool => $entry['last'] >= $oldest);
    }

    /** Rejects one logged message: it is removed and nothing is learned from it. */
    public function dismiss(string $id): void
    {
        try {
            Cache::lock('internal-ai:unknown', 5)->block(2, function () use ($id): void {
                $entries = $this->entries();
                unset($entries[$id]);
                Storage::disk('local')->put(self::FILE, (string) json_encode($entries, JSON_UNESCAPED_UNICODE));
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function clear(): void
    {
        Storage::disk('local')->delete(self::FILE);
    }

    /** Null when the message must not be kept at all. */
    public function sanitise(string $message): ?string
    {
        if (preg_match('/password|passcode|\botp\b|\bpin\b|\bcvv\b|card number|পাসওয়ার্ড|পিন/iu', $message) === 1) {
            return null;
        }

        $message = preg_replace([
            '#https?://\S+#u', '/\S+@\S+/u', '/\bord-[a-z0-9-]+/iu', '/(?:\d[\s\-]?){5,}/u',
            '/\b(my name is|amar nam|i am|ami)\s+\S+(\s+\S+)?/iu', '/(আমার নাম)\s+\S+(\s+\S+)?/u',
            '/\b(address|thikana|ঠিকানা)\b.*$/iu',
        ], ['[link]', '[email]', '[order]', '[number]', '$1 [name]', '$1 [name]', '$1 [removed]'], $message) ?? '';

        $message = mb_substr(trim($message), 0, 120);

        return mb_strlen($message) < 2 ? null : $message;
    }
}
