<?php

declare(strict_types=1);

namespace App\Modules\Users;

/**
 * Rank-gated avatar frames.
 *
 * The catalog lives in the `avatars.frames` setting: each frame has a `key`
 * (the client ships `<key>.webp`), a Persian `name`, an `animated` flag and
 * `unlock_tier`, the rank tier position (1 = lowest tier) that unlocks it.
 * A player owns every frame whose unlock_tier is at or below their current
 * tier's position, so frames follow the score both ways: dropping a tier
 * hides frames above it until the player climbs back.
 *
 * The stored choice (users.avatar_frame) is NULL for automatic (the newest
 * frame the rank unlocks), 'none' for no frame, or a catalog key. What other
 * players see is always {@see effective()}, never the raw column.
 */
final class AvatarFrames
{
    public const AUTO = 'auto';
    public const NONE = 'none';

    /** @var (\Closure(): array{0: list<array>, 1: list<array>})|null */
    public static ?\Closure $loader = null;

    /** @var list<array>|null rank tiers ordered by min_score */
    private static ?array $tiers = null;

    /** @var list<array>|null */
    private static ?array $catalog = null;

    /** Forget the cached tiers and catalog (start of every request, after changes). */
    public static function reset(): void
    {
        self::$tiers = null;
        self::$catalog = null;
    }

    private static function load(): void
    {
        if (self::$tiers !== null) {
            return;
        }
        [$tiers, $catalog] = self::$loader ? (self::$loader)() : [[], []];
        self::$tiers = array_values($tiers);
        self::$catalog = array_values(array_filter((array) $catalog, 'is_array'));
    }

    /** @return list<array{key: string, name: string, animated: bool, unlock_tier: int}> */
    public static function catalog(): array
    {
        self::load();
        return array_map(fn (array $f) => [
            'key' => (string) $f['key'],
            'name' => (string) ($f['name'] ?? $f['key']),
            'animated' => (bool) ($f['animated'] ?? false),
            'unlock_tier' => (int) ($f['unlock_tier'] ?? 1),
        ], self::$catalog);
    }

    /** Rank tiers, lowest first. */
    public static function tiers(): array
    {
        self::load();
        return self::$tiers;
    }

    /** Position (1-based) of the tier a score falls in; 0 when no tiers exist. */
    public static function tierPosition(int $score): int
    {
        $pos = 0;
        foreach (self::tiers() as $i => $t) {
            if ($score >= (int) $t['min_score'] && ($t['max_score'] === null || $score < (int) $t['max_score'])) {
                $pos = $i + 1;
            }
        }
        return $pos;
    }

    /** @return list<string> keys the score unlocks, in catalog order */
    public static function unlockedKeys(int $score): array
    {
        $pos = self::tierPosition($score);
        $keys = [];
        foreach (self::catalog() as $f) {
            if ($f['unlock_tier'] <= $pos) {
                $keys[] = $f['key'];
            }
        }
        return $keys;
    }

    /** The frame others see: the choice if still unlocked, the automatic pick, or null. */
    public static function effective(?string $choice, int $score): ?string
    {
        if ($choice === self::NONE) {
            return null;
        }
        $unlocked = self::unlockedKeys($score);
        if ($choice !== null && $choice !== self::AUTO && in_array($choice, $unlocked, true)) {
            return $choice;
        }
        return self::auto($score);
    }

    /** Automatic pick: the highest-tier unlocked frame, the later one on a tie. */
    public static function auto(int $score): ?string
    {
        $pos = self::tierPosition($score);
        $best = null;
        foreach (self::catalog() as $f) {
            if ($f['unlock_tier'] <= $pos && ($best === null || $f['unlock_tier'] >= $best['unlock_tier'])) {
                $best = $f;
            }
        }
        return $best['key'] ?? null;
    }

    /** Effective frame for a users row (or a join holding avatar_frame and score). */
    public static function forRow(array $u): ?string
    {
        return self::effective($u['avatar_frame'] ?? null, (int) ($u['score'] ?? 0));
    }
}
