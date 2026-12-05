<?php

declare(strict_types=1);

namespace App\Modules\Uploads;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Uuid;

/**
 * Image uploads only (JPEG/PNG/WebP). Validation: upload origin, size limit,
 * server-side MIME sniffing (finfo), extension allowlist derived from the sniffed
 * type (client filename/extension ignored), pixel-dimension limit (decompression
 * bombs), full decode and RE-ENCODE with GD (strips EXIF/metadata and embedded
 * payloads). Stored under a random name outside the web root; never executed.
 * Receipts and ticket attachments are private and served only after authorization
 * or via short-lived signed links.
 */
final class FileService
{
    public const PURPOSES = [
        // purpose => [visibility, owner types allowed, staff permission(s) required]
        'receipt' => ['private', ['user'], null],
        'ticket' => ['private', ['user', 'admin'], 'tickets.reply'],
        'room_image' => ['public', ['admin'], 'rooms.create|rooms.update'],
        'banner' => ['public', ['admin'], 'banners.manage'],
        'badge' => ['public', ['admin'], 'badges.manage'],
        'announcement' => ['public', ['admin'], 'announcements.manage'],
        'rank_icon' => ['public', ['admin'], 'owner'],
        'logo' => ['public', ['admin'], 'owner'],
    ];
    private const MIME_EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const MAX_DIMENSION = 4096;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
    ) {
    }

    private function root(): string
    {
        return rtrim((string) $this->config->get('paths.uploads', KZ_ROOT . '/storage/uploads'), '/');
    }

    private function key(): string
    {
        return hash_hmac('sha256', 'kz-file-links-v1', (string) $this->config->get('app.key', ''));
    }

    public function authorizePurpose(AuthContext $a, string $purpose): void
    {
        if (!isset(self::PURPOSES[$purpose])) {
            throw \App\Core\ValidationException::field('purpose', 'uploads.purpose_invalid');
        }
        [, $owners, $perm] = self::PURPOSES[$purpose];
        $ownerType = $a->accountType();
        if (!in_array($ownerType, $owners, true)) {
            throw ApiException::forbidden();
        }
        if ($ownerType === 'admin' && $perm !== null) {
            if ($perm === 'owner' ? !$a->isOwner() : !array_filter(explode('|', $perm), fn ($p) => $a->can($p))) {
                throw ApiException::forbidden();
            }
        }
    }

    /** @param array{name?:string,type?:string,tmp_name:string,error:int,size:int} $file */
    public function upload(AuthContext $a, string $purpose, array $file): array
    {
        $this->authorizePurpose($a, $purpose);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw ApiException::unprocessable(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE ? 'uploads.too_large' : 'uploads.missing', ['max' => $this->settings->int('uploads.max_kb')]);
        }
        $tmp = $file['tmp_name'];
        if (!is_uploaded_file($tmp) && !$this->config->get('uploads.allow_non_http_upload', false)) {
            throw ApiException::unprocessable('uploads.failed');
        }
        $maxKb = $this->settings->int('uploads.max_kb');
        $size = (int) filesize($tmp);
        if ($size <= 0 || $size > $maxKb * 1024) {
            throw ApiException::unprocessable('uploads.too_large', ['max' => $maxKb]);
        }
        $quota = $this->settings->int('uploads.daily_quota');
        $today = (int) $this->db->value('SELECT COUNT(*) FROM files WHERE owner_type = ? AND owner_id = ? AND created_at > ?', [$a->accountType(), $a->id, Clock::dbOffset('-1 day')]);
        if ($quota > 0 && $today >= $quota) {
            throw new ApiException('uploads.quota_exceeded', 429, [], [], 'upload_quota_exceeded');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!isset(self::MIME_EXT[$mime])) {
            throw new ApiException('uploads.type_not_allowed', 415, [], [], 'type_not_allowed');
        }
        $info = @getimagesize($tmp);
        if ($info === false || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            throw ApiException::unprocessable('uploads.invalid_image');
        }
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png' => @imagecreatefrompng($tmp),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
        };
        if (!$img) {
            throw ApiException::unprocessable('uploads.invalid_image');
        }
        $outMime = $mime === 'image/webp' && !function_exists('imagewebp') ? 'image/png' : $mime;
        $publicId = Uuid::v4();
        $rel = Clock::now()->format('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . self::MIME_EXT[$outMime];
        $abs = $this->root() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) {
            throw new \RuntimeException('cannot create upload dir');
        }
        if ($outMime !== 'image/jpeg') {
            imagesavealpha($img, true);
        }
        $ok = match ($outMime) {
            'image/jpeg' => imagejpeg($img, $abs, 85),
            'image/png' => imagepng($img, $abs, 6),
            'image/webp' => imagewebp($img, $abs, 85),
        };
        imagedestroy($img);
        if (!$ok) {
            throw ApiException::unprocessable('uploads.failed');
        }
        @chmod($abs, 0640);
        $id = $this->db->insert('files', [
            'public_id' => $publicId,
            'owner_type' => $a->accountType(),
            'owner_id' => $a->id,
            'purpose' => $purpose,
            'visibility' => self::PURPOSES[$purpose][0],
            'storage_path' => $rel,
            'mime' => $outMime,
            'size_bytes' => (int) filesize($abs),
            'width' => $info[0],
            'height' => $info[1],
            'sha256' => hash_file('sha256', $abs),
            'original_sha256' => hash_file('sha256', $tmp),
            'created_at' => Clock::db(),
        ]);
        $this->audit->log('uploads.created', 'file', $id, null, ['purpose' => $purpose, 'mime' => $outMime]);
        return $this->present($this->db->one('SELECT * FROM files WHERE id = ?', [$id]));
    }

    public function present(array $f): array
    {
        return [
            'id' => $f['public_id'],
            'purpose' => $f['purpose'],
            'visibility' => $f['visibility'],
            'mime' => $f['mime'],
            'size_bytes' => (int) $f['size_bytes'],
            'width' => $f['width'] !== null ? (int) $f['width'] : null,
            'height' => $f['height'] !== null ? (int) $f['height'] : null,
            'created_at' => Clock::iso($f['created_at']),
        ];
    }

    public function find(string $publicId): array
    {
        $f = \App\Support\Uuid::isValid($publicId) ? $this->db->one('SELECT * FROM files WHERE public_id = ? AND deleted_at IS NULL', [$publicId]) : null;
        return $f ?? throw ApiException::notFound();
    }

    /** Used by deposits/tickets: the file must exist, belong to the actor and match the purpose. */
    public function assertOwnedFile(string $publicId, string $ownerType, int $ownerId, string $purpose): array
    {
        $f = $this->find($publicId);
        if ($f['owner_type'] !== $ownerType || (int) $f['owner_id'] !== $ownerId || $f['purpose'] !== $purpose) {
            throw ApiException::notFound();
        }
        return $f;
    }

    public function assertPublicImage(string $publicId): array
    {
        $f = $this->find($publicId);
        if ($f['visibility'] !== 'public') {
            throw \App\Core\ValidationException::field('image_file_id', 'rooms.image_invalid');
        }
        return $f;
    }

    /** Authorization for private files (IDOR-safe: unauthorized looks like not found). */
    public function canView(?AuthContext $a, array $f): bool
    {
        if ($f['visibility'] === 'public') {
            return true;
        }
        if ($a === null) {
            return false;
        }
        if ($f['owner_type'] === $a->accountType() && (int) $f['owner_id'] === $a->id) {
            return true;
        }
        if ($a->isUser()) {
            // a user may see staff attachments posted on their own ticket
            if ($f['purpose'] === 'ticket') {
                return (bool) $this->db->value(
                    'SELECT 1 FROM ticket_attachments ta JOIN ticket_messages m ON m.id = ta.message_id JOIN tickets t ON t.id = m.ticket_id WHERE ta.file_id = ? AND t.user_id = ?',
                    [$f['public_id'], $a->id]
                );
            }
            return false;
        }
        return match ($f['purpose']) {
            'receipt' => $a->can('deposits.review'),
            'ticket' => $a->can('tickets.view') || $a->can('tickets.reply'),
            default => false,
        };
    }

    public function absolutePath(array $f): string
    {
        $path = realpath($this->root() . '/' . $f['storage_path']);
        $root = realpath($this->root());
        if ($path === false || $root === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            throw ApiException::notFound(); // path traversal guard
        }
        return $path;
    }

    public function signedLink(array $f): array
    {
        $exp = Clock::now()->getTimestamp() + max(30, $this->settings->int('uploads.link_ttl_seconds'));
        $sig = hash_hmac('sha256', $f['public_id'] . '|' . $exp, $this->key());
        return ['url' => '/api/v1/files/' . $f['public_id'] . '?exp=' . $exp . '&sig=' . $sig, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $exp)];
    }

    public function verifySignature(string $publicId, string $exp, string $sig): bool
    {
        if (!ctype_digit($exp) || (int) $exp < Clock::now()->getTimestamp()) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $publicId . '|' . $exp, $this->key()), $sig);
    }
}
