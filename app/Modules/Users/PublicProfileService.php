<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Clock;
use App\Core\Container;

/**
 * Builds public player profiles. Privacy filtering happens HERE (server side):
 * hidden fields are omitted entirely. Email, phone, bank details, IPs, sessions
 * and security data are never part of a public profile.
 */
final class PublicProfileService
{
    /** @var array<string, callable(array $user): mixed> providers for optional sections */
    private static array $sections = [];

    public function __construct(private readonly Container $container)
    {
    }

    /** Register a section provider: key => [privacy flag, callable(Container, user)]. */
    public static function registerSection(string $key, string $privacyFlag, callable $provider): void
    {
        self::$sections[$key] = [$privacyFlag, $provider];
    }

    public function build(array $u, array $privacyDefaults): array
    {
        $privacy = UserPresenter::privacy($u, $privacyDefaults);
        $out = [
            'id' => $u['public_id'],
            'display_name' => $u['display_name'],
            'avatar' => $u['avatar'],
            'avatar_frame' => AvatarFrames::forRow($u),
            'codm_username' => $u['codm_username'],
        ];
        if (!empty($privacy['show_codm_uid'])) {
            $out['codm_uid'] = $u['codm_uid'];
        }
        if (!empty($privacy['show_score'])) {
            $out['score'] = (int) $u['score'];
        }
        if (!empty($privacy['show_join_date'])) {
            $out['joined_at'] = Clock::iso($u['created_at']);
        }
        self::bootSections();
        foreach (self::$sections as $key => [$flag, $provider]) {
            if (!empty($privacy[$flag])) {
                $out[$key] = $provider($this->container, $u);
            }
        }
        return $out;
    }

    private static bool $booted = false;

    /** Sections contributed by other modules (rank, badges, matches). */
    private static function bootSections(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        foreach (glob(dirname(__DIR__) . '/*/profile_sections.php') ?: [] as $f) {
            (require $f)();
        }
    }
}
