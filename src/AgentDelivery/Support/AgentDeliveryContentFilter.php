<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Support;

use Capell\AgentDelivery\Data\AgentDeliveryChunkData;

/**
 * Decides what public Agent Delivery output may carry. Keys are compared by their
 * letters and digits alone, so `adminUrl`, `admin-url` and `admin_url` are one key, and
 * values are matched by shape rather than by substring, so a word such as "desk-lamp"
 * or "task-based" is not mistaken for a secret key.
 */
final class AgentDeliveryContentFilter
{
    /**
     * Keys that must never appear in public contributor metadata output.
     *
     * @var list<string>
     */
    private const array BLOCKED_KEYS = [
        'model_id',
        'internal_model_id',
        'model_class',
        'model_type',
        'field_path',
        'admin_url',
        'admin_path',
        'edit_url',
        'filament_url',
        'signed_url',
        'secret_prompt',
        'prompt',
        'system_prompt',
        'api_key',
        'api_secret',
        'token',
        'password',
        'internal_id',
        'permission',
        'permissions',
    ];

    /**
     * Shapes that identify a secret or an authoring address anywhere in text: an
     * `sk-` key, a bearer credential, an admin or Filament path, and a signed editor URL.
     */
    private const string LEAK_PATTERN = '#(?<![A-Za-z0-9])sk-[A-Za-z0-9_-]{6,}'
        . '|(?<![A-Za-z0-9])bearer\s+[A-Za-z0-9._~+/=-]{8,}'
        . '|/(?:admin|filament)(?![A-Za-z0-9_-])'
        . '|signed[-_]editor[-_]url|signed_url#i';

    /**
     * Phrases that mark a metadata value as an internal note rather than public information.
     *
     * @var list<string>
     */
    private const array INTERNAL_NOTE_PHRASES = [
        'secret prompt',
        'system prompt',
        'api key',
        'api_key',
        'api secret',
        'api_secret',
    ];

    /** @var array<string, true>|null */
    private static ?array $blockedKeys = null;

    public static function isBlockedKey(int|string $key): bool
    {
        if (! is_string($key)) {
            return false;
        }

        self::$blockedKeys ??= array_fill_keys(array_map(self::normaliseKey(...), self::BLOCKED_KEYS), true);

        return isset(self::$blockedKeys[self::normaliseKey($key)]);
    }

    /**
     * Whether a metadata value is a secret, an authoring address or an internal note.
     */
    public static function isBlockedMetadataValue(string $value): bool
    {
        if (self::containsLeak($value)) {
            return true;
        }

        $normalised = strtolower($value);

        return array_any(self::INTERNAL_NOTE_PHRASES, static fn (string $phrase): bool => str_contains($normalised, $phrase));
    }

    public static function containsLeak(string $value): bool
    {
        return preg_match(self::LEAK_PATTERN, $value) === 1;
    }

    /**
     * A chunk is served only when none of its text carries a secret or an authoring address.
     */
    public static function allowsChunk(AgentDeliveryChunkData $chunk): bool
    {
        return array_all(
            [$chunk->heading, $chunk->summary ?? '', $chunk->body, $chunk->sourceUrl],
            static fn (string $text): bool => ! self::containsLeak($text),
        );
    }

    private static function normaliseKey(string $key): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
    }
}
