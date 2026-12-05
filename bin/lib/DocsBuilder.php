<?php

declare(strict_types=1);

use App\Core\Lang;
use App\Core\Router;

/**
 * Builds api.md and docs/openapi.json from the real router (app/Modules/*\/routes.php)
 * plus the hand-written endpoint documentation in docs/spec/*.php.
 *
 * It also verifies the documentation against the code:
 *  - every registered route is documented and every documented route exists;
 *  - every success message key exists in the Persian catalog (app/Lang/fa.php);
 *  - every documented error "STATUS code key" triple is actually thrown somewhere in app/.
 */
final class DocsBuilder
{
    public array $problems = [];
    private array $routes = [];
    private array $spec = [];
    private array $errorCatalog = [];
    private array $intro = [];
    private array $examples = [];

    private const GROUP_ORDER = ['System', 'Authentication', 'Profile', 'Sessions', 'Admin/Owner', 'Users', 'Rooms', 'Teams', 'Wallet', 'Results', 'Rankings', 'Seasons', 'Badges', 'Notifications', 'Tickets', 'Home', 'Audit/security', 'Uploads'];

    public function __construct(private string $root)
    {
        if (!defined('KZ_ROOT')) {
            define('KZ_ROOT', $root);
        }
        $router = new Router();
        foreach (glob($root . '/app/Modules/*/routes.php') ?: [] as $file) {
            (require $file)($router);
        }
        (static function () use ($router, $root): void {
            require $root . '/app/Routes/system.php';
        })();
        $this->routes = $router->routes();
        foreach ($this->routes as $r) {
            $this->intro[$r['method'] . ' ' . $r['pattern']] = ControllerIntrospector::inspect($r['handler'][0], $r['handler'][1]);
        }
        $exFile = $root . '/docs/examples.json';
        $this->examples = is_file($exFile) ? (json_decode((string) file_get_contents($exFile), true) ?: []) : [];
        foreach (glob($root . '/docs/spec/*.php') ?: [] as $file) {
            $this->spec += require $file;
        }
        $this->errorCatalog = $this->scanErrors();
        $this->verify();
    }

    /** status|code|key => true, scanned from every ApiException thrown in app/. */
    private function scanErrors(): array
    {
        $out = ['422|validation_failed|errors.validation' => true];
        $defaults = ['notFound' => [404, 'not_found', 'errors.not_found'], 'forbidden' => [403, 'forbidden', 'errors.forbidden'], 'conflict' => [409, 'conflict', null], 'unprocessable' => [422, 'unprocessable', null]];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/app'));
        foreach ($it as $f) {
            if (!str_ends_with((string) $f, '.php')) {
                continue;
            }
            $s = (string) file_get_contents((string) $f);
            foreach (['notFound', 'forbidden', 'conflict', 'unprocessable', 'new'] as $kind) {
                $needle = $kind === 'new' ? 'new ApiException(' : "ApiException::$kind(";
                $off = 0;
                while (($p = strpos($s, $needle, $off)) !== false) {
                    [$args, $end] = ControllerIntrospector::splitArgsPublic($s, $p + strlen($needle));
                    $off = max($end, $p + 1);
                    $args = array_map('trim', $args);
                    preg_match_all("/'([a-z_]+\\.[a-z_]+)'/", $args[0] ?? '', $km);
                    $keys = $km[1];
                    if ($kind === 'new') {
                        $st = (int) ($args[1] ?? 400);
                        $codeArg = $args[4] ?? '';
                    } else {
                        [$st, $defCode, $defKey] = $defaults[$kind];
                        if ($keys === [] && $defKey !== null && trim($args[0] ?? '') === '') {
                            $keys = [$defKey];
                        }
                        $codeArg = $kind === 'unprocessable' ? ($args[2] ?? '') : '';
                    }
                    foreach ($keys as $key) {
                        if (preg_match("/^'([a-z_]+)'$/", $codeArg, $cm)) {
                            $code = $cm[1];
                        } elseif ($kind === 'new') {
                            $parts = explode('.', $key);
                            $code = (string) end($parts);
                        } else {
                            $code = $defCode;
                        }
                        $out["$st|$code|$key"] = true;
                    }
                }
            }
        }
        return $out;
    }

    private function verify(): void
    {
        $seen = [];
        foreach ($this->routes as $r) {
            $k = $r['method'] . ' ' . $r['pattern'];
            $seen[$k] = true;
            if (!isset($this->spec[$k])) {
                $this->problems[] = "Route not documented: $k";
            }
        }
        foreach ($this->spec as $k => $d) {
            if (!isset($seen[$k])) {
                $this->problems[] = "Documented route does not exist: $k";
            }
            if (!in_array($d['group'] ?? '', self::GROUP_ORDER, true)) {
                $this->problems[] = "Unknown group for $k";
            }
            if (!Lang::has($d['msg'] ?? '')) {
                $this->problems[] = "Message key missing in fa.php for $k: " . ($d['msg'] ?? '(none)');
            }
            $ex = $this->examples[$k] ?? null;
            if ($ex !== null && Lang::has($d['msg'] ?? '')) {
                $matched = false;
                foreach (array_merge([$d['msg']], $d['alt_msgs'] ?? []) as $mk) {
                    $pattern = '/^' . preg_replace('/\\\\:[a-z_]+/', '.+', preg_quote(Lang::get($mk), '/')) . '$/us';
                    $matched = $matched || preg_match($pattern, (string) ($ex['response']['message'] ?? ''));
                }
                if (!$matched) {
                    $this->problems[] = "Captured response message for $k does not match documented key {$d['msg']}: " . ($ex['response']['message'] ?? '');
                }
                if ((int) $ex['status'] !== (int) ($d['status'] ?? 200)) {
                    $this->problems[] = "Captured status for $k is {$ex['status']} but documented " . ($d['status'] ?? 200);
                }
            }
            $in = $this->intro[$k] ?? null;
            if ($in !== null) {
                if (empty($d['raw']) && !in_array($d['msg'] ?? '', $in['all_keys'], true) && $in['all_keys'] !== []) {
                    $this->problems[] = "Message key for $k not used by its controller: {$d['msg']} (controller uses: " . implode(', ', $in['messages']) . ')';
                }
                if ($in['created'] && ($d['status'] ?? 200) !== 201 && $in['messages'] !== [] && !in_array('common.ok', $in['messages'], true)) {
                    $this->problems[] = "$k returns 201 Created but is documented as " . ($d['status'] ?? 200);
                }
                if (!$in['created'] && ($d['status'] ?? 200) === 201) {
                    $this->problems[] = "$k is documented as 201 but the controller never returns Response::created";
                }
                foreach (['body', 'query'] as $part) {
                    if ($in[$part] === []) {
                        continue;
                    }
                    foreach (array_keys($d[$part] ?? []) as $f) {
                        if ($f === '…' || in_array($f, $d['unvalidated'] ?? [], true) || ($part === 'query' && in_array($f, ['page', 'per_page'], true))) {
                            continue;
                        }
                        if (!array_key_exists($f, $in[$part])) {
                            $this->problems[] = "$k documents $part field `$f` that the controller does not accept (accepts: " . implode(', ', array_keys($in[$part])) . ')';
                        }
                    }
                }
            }
            foreach ($d['errors'] ?? [] as $e) {
                [$st, $code, $key] = $this->parseError($e);
                if (!isset($this->errorCatalog["$st|$code|$key"])) {
                    $this->problems[] = "Error not thrown by code for $k: $st $code $key";
                }
            }
        }
    }

    private function parseError(string $e): array
    {
        if (!preg_match('/^(\d{3}) ([a-z_]+) ([a-z_]+\.[a-z_]+)(?:\s+—\s+(.*))?$/u', $e, $m)) {
            $this->problems[] = "Malformed error entry: $e";
            return [0, '', '', ''];
        }
        return [(int) $m[1], $m[2], $m[3], $m[4] ?? ''];
    }

    // ------------------------------------------------------------------ helpers

    private function middleware(array $r): array
    {
        $info = ['auth' => [], 'perms' => [], 'owner' => false, 'rate' => null, 'idem' => null, 'module' => null, 'maintenance' => false, 'pw' => false];
        foreach ($r['middleware'] as $m) {
            [$name, $arg] = array_pad(explode(':', $m, 2), 2, null);
            match ($name) {
                'auth' => $info['auth'] = array_values(array_diff(explode(',', (string) $arg), ['pw'])) + [] ?: [],
                'perm' => $info['perms'] = explode('|', (string) $arg),
                'owner' => $info['owner'] = true,
                'rate' => $info['rate'] = $arg,
                'idem' => $info['idem'] = $arg ?? 'required',
                'module' => $info['module'] = $arg,
                'maintenance' => $info['maintenance'] = true,
                default => null,
            };
            if ($name === 'auth' && str_contains((string) $arg, 'pw')) {
                $info['pw'] = true;
            }
        }
        return $info;
    }

    private function authText(array $mw): string
    {
        if ($mw['auth'] === []) {
            return 'Public (no token)';
        }
        $types = ['user' => 'User', 'admin' => 'Admin', 'owner' => 'Owner'];
        $t = 'Bearer token — ' . implode(' / ', array_map(fn ($a) => $types[$a] ?? $a, $mw['auth']));
        if ($mw['owner']) {
            $t .= '; **Owner only**';
        }
        if ($mw['perms'] !== []) {
            $t .= '; permission ' . implode(' **or** ', array_map(fn ($p) => "`$p`", $mw['perms'])) . ' (Owner always allowed)';
        }
        if ($mw['pw']) {
            $t .= '; reachable during a forced password change';
        }
        return $t;
    }

    private function autoErrors(array $mw, array $d): array
    {
        $e = [];
        if (!empty($d['body']) || !empty($d['query'])) {
            $e[] = [422, 'validation_failed', 'errors.validation', '`errors` = {field: [Persian messages]}'];
        }
        if ($mw['auth'] !== []) {
            $e[] = [401, 'unauthenticated', 'errors.unauthenticated', 'also `token_expired`, `token_invalid`, `session_revoked`'];
            $e[] = [403, 'account_banned', 'errors.account_banned', 'also `account_suspended`'];
            if (!$mw['pw'] && array_intersect($mw['auth'], ['admin', 'owner']) !== []) {
                $e[] = [403, 'must_change_password', 'auth.must_change_password', 'admin with a temporary password'];
            }
        }
        if ($mw['owner']) {
            $e[] = [403, 'owner_only', 'errors.owner_only', ''];
        }
        if ($mw['perms'] !== []) {
            $e[] = [403, 'forbidden', 'errors.forbidden', 'missing permission'];
        }
        if ($mw['idem'] === 'required') {
            $e[] = [400, 'idempotency_key_required', 'errors.idempotency_key_required', 'missing/invalid `Idempotency-Key`'];
        }
        if ($mw['idem'] !== null) {
            $e[] = [409, 'idempotency_in_progress', 'errors.idempotency_in_progress', 'same key still processing'];
            $e[] = [422, 'idempotency_key_reused', 'errors.idempotency_key_reused', 'same key, different body'];
        }
        if ($mw['rate'] !== null) {
            $e[] = [429, 'rate_limited', 'errors.too_many_requests', "limiter `{$mw['rate']}`; `Retry-After` header"];
        }
        if ($mw['module'] !== null) {
            $e[] = [503, 'module_disabled', 'errors.module_disabled', "module `{$mw['module']}` switched off by Owner"];
        }
        if ($mw['maintenance']) {
            $e[] = [503, 'maintenance', 'errors.maintenance', ''];
        }
        return $e;
    }

    private function msg(string $key): string
    {
        return Lang::get($key);
    }

    private function envelope(array $d, string $method, string $path): array
    {
        $ex = $this->examples[$method . ' ' . $path] ?? null;
        if ($ex !== null && empty($d['raw'])) {
            return $ex['response'];
        }
        $ok = $d['success'] ?? true;
        $env = ['success' => $ok, 'message' => $this->msg($d['msg']), 'data' => $d['data'] ?? null, 'errors' => null];
        if (!$ok) {
            $env['code'] = $d['code'] ?? 'not_found';
        }
        $env['request_id'] = 'f50561a3aa869f17-ae118fdf';
        return $env;
    }

    private function isCaptured(array $r): bool
    {
        return isset($this->examples[$r['method'] . ' ' . $r['pattern']]);
    }

    private function json(mixed $v): string
    {
        return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function sorted(): array
    {
        $byGroup = [];
        foreach ($this->routes as $r) {
            $k = $r['method'] . ' ' . $r['pattern'];
            if (!isset($this->spec[$k])) {
                continue;
            }
            $byGroup[$this->spec[$k]['group']][] = [$r, $this->spec[$k]];
        }
        $out = [];
        foreach (self::GROUP_ORDER as $g) {
            if (isset($byGroup[$g])) {
                $out[$g] = $byGroup[$g];
            }
        }
        return $out;
    }

    private static function anchor(string $s): string
    {
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9 \-]/', '', $s);
        return str_replace(' ', '-', (string) $s);
    }

    // ------------------------------------------------------------------ markdown

    public function markdown(): string
    {
        $groups = $this->sorted();
        $count = count($this->routes);
        $L = [];
        $L[] = '# KILLZONE API v1 — Endpoint Reference';
        $L[] = '';
        $L[] = '> Generated by `php bin/gen-docs.php` from the real route table (`app/Modules/*/routes.php`) and `docs/spec/*.php`. '
            . 'The test suite (`tests/Unit/DocsTest.php`) fails if a route is undocumented, a message key is missing from the Persian catalog, '
            . 'a documented error is not thrown by the code, or this file is stale. Machine-readable: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.0.3).';
        $L[] = '';
        $L[] = "**$count endpoints.**";
        $L[] = '';
        $L[] = '## Contents';
        $L[] = '';
        $L[] = '- [Conventions](#conventions)';
        foreach ($groups as $g => $items) {
            $L[] = "- [$g](#" . self::anchor($g) . ') (' . count($items) . ')';
        }
        $L[] = '- [Error code reference](#error-code-reference)';
        $L[] = '';
        $L[] = $this->conventions();
        foreach ($groups as $g => $items) {
            $L[] = "## $g";
            $L[] = '';
            $L[] = '| Method | Path | Access |';
            $L[] = '|---|---|---|';
            foreach ($items as [$r, $d]) {
                $L[] = "| `{$r['method']}` | `{$r['pattern']}` | " . $this->authText($this->middleware($r)) . ' |';
            }
            $L[] = '';
            foreach ($items as [$r, $d]) {
                $L[] = $this->endpointMd($r, $d);
            }
        }
        $L[] = $this->errorReference();
        return implode("\n", $L) . "\n";
    }

    private function endpointMd(array $r, array $d): string
    {
        $mw = $this->middleware($r);
        $L = [];
        $L[] = "### `{$r['method']} {$r['pattern']}`";
        $L[] = '';
        $L[] = $d['summary'];
        $L[] = '';
        $L[] = '- **Access:** ' . $this->authText($mw);
        $extras = [];
        if ($mw['rate']) {
            $extras[] = "rate limiter `{$mw['rate']}`";
        }
        if ($mw['idem'] === 'required') {
            $extras[] = '**`Idempotency-Key` header required**';
        } elseif ($mw['idem'] === 'optional') {
            $extras[] = '`Idempotency-Key` header optional (honoured when sent)';
        }
        if ($mw['module']) {
            $extras[] = "module switch `{$mw['module']}`";
        }
        if ($mw['maintenance']) {
            $extras[] = 'blocked in maintenance mode';
        }
        if ($extras !== []) {
            $L[] = '- **Protections:** ' . implode(', ', $extras);
        }
        $params = [];
        preg_match_all('/\{([a-z_]+)\}/', $r['pattern'], $pm);
        foreach ($pm[1] as $p) {
            $params[] = "`$p`";
        }
        if ($params !== []) {
            $L[] = '- **Path parameters:** ' . implode(', ', $params) . ' (public UUID for users/rooms/teams/… ; numeric id for catalog rows)';
        }
        $in = $this->intro[$r['method'] . ' ' . $r['pattern']] ?? ['body' => [], 'query' => [], 'paginated' => false];
        foreach (['query' => 'Query parameters', 'body' => 'Request body (JSON)'] as $k => $title) {
            $rows = $this->fieldRows($k, $d, $in);
            if ($rows === []) {
                continue;
            }
            if ($k === 'body' && $r['pattern'] === '/api/v1/uploads') {
                $title = 'Request body (multipart/form-data)';
            }
            $L[] = "- **$title:**";
            $L[] = '';
            $L[] = '  | Field | Validation (enforced by code) | Notes |';
            $L[] = '  |---|---|---|';
            foreach ($rows as $f => [$rule, $note]) {
                $L[] = "  | `$f` | " . ($rule !== '' ? '`' . str_replace('|', '\\|', $rule) . '`' : '') . ' | ' . str_replace('|', '\\|', $note) . ' |';
            }
            $L[] = '';
        }
        if (($in['paginated'] ?? false) && !isset($d['query']['page'])) {
            $d['query']['page'] = 'page';
        }
        $exReq = $this->examples[$r['method'] . ' ' . $r['pattern']]['request'] ?? null;
        if ($r['method'] !== 'GET' && is_array($exReq) && $exReq !== [] && $r['pattern'] !== '/api/v1/uploads') {
            $L[] = '- **Example request body** (from the test suite):';
            $L[] = '';
            $L[] = '```json';
            $L[] = $this->json($exReq);
            $L[] = '```';
            $L[] = '';
        }
        if (isset($d['query']['page'])) {
            $L[] = '- **Pagination:** `page`/`per_page` → `data.pagination` `{page, per_page, total, total_pages}`.';
        }
        $status = $d['status'] ?? 200;
        if (!empty($d['raw'])) {
            $L[] = "- **Response $status:** raw image bytes (`Content-Type` from the stored file), not the JSON envelope. Errors use the envelope.";
        } else {
            $L[] = "- **Response $status** (" . ($this->isCaptured($r) ? 'real response recorded from the test suite; lists truncated to 2 items' : 'illustrative') . '):';
            $L[] = '';
            $L[] = '```json';
            $L[] = $this->json($this->envelope($d, $r['method'], $r['pattern']));
            $L[] = '```';
        }
        if (!empty($d['notes'])) {
            $L[] = '';
            $L[] = '- **Notes:** ' . str_replace("\n", "\n  ", $d['notes']);
        }
        $errs = [];
        foreach ($d['errors'] ?? [] as $e) {
            $errs[] = $this->parseError($e);
        }
        $errs = array_merge($errs, $this->autoErrors($mw, $d));
        if ($errs !== []) {
            $L[] = '- **Errors:**';
            $L[] = '';
            $L[] = '  | HTTP | code | message (fa) | when |';
            $L[] = '  |---|---|---|---|';
            foreach ($errs as [$st, $code, $key, $note]) {
                $L[] = "  | $st | `$code` | " . $this->msg($key) . ' | ' . str_replace('|', '\\|', $note) . ' |';
            }
        }
        $L[] = '';
        return implode("\n", $L);
    }

    /** field => [code rule string, doc note]; code rules win, spec notes annotate. */
    private function fieldRows(string $part, array $d, array $in): array
    {
        $rows = [];
        foreach ($in[$part] ?? [] as $f => $rule) {
            $rows[$f] = [is_array($rule) ? implode('|', $rule) : (string) $rule, ''];
        }
        if ($part === 'query' && ($in['paginated'] ?? false)) {
            $rows += ['page' => ['nullable|int|min:1', 'page number (default 1)'], 'per_page' => ['nullable|int|min:1|max:100', 'page size (default 20)']];
        }
        foreach ($d[$part] ?? [] as $f => $note) {
            if ($f === '…') {
                $rows[$f] = ['', $note];
                continue;
            }
            if (isset($rows[$f])) {
                // the code rule is authoritative: drop a leading constraint-only phrase from the note
                $note = (string) preg_replace('/^(required|optional|nullable)(\s+(int|string|bool|uuid|array|object|email|chars?|[\d–≤≥<>\-]+))*\s*(;\s*|—\s*|$)/u', '', $note);
                if ($note !== '') {
                    $rows[$f][1] = $note;
                }
            } else {
                $rows[$f] = ['', $note];
            }
        }
        return $rows;
    }

    private function conventions(): string
    {
        $rl = require $this->root . '/app/Config/defaults.php';
        $rates = $rl['rate_limits'] ?? [];
        $rateRows = '';
        foreach ($rates as $k => [$max, $win]) {
            $rateRows .= "| `$k` | $max | {$win}s |\n";
        }
        $ok = $this->json(['success' => true, 'message' => Lang::get('wallet.balance'), 'data' => ['available' => 45000, 'reserved' => 0, 'total' => 45000, 'currency' => 'toman', 'updated_at' => '2026-12-06T10:00:00Z'], 'errors' => null, 'code' => null, 'request_id' => '01J9Z3K6Q4V8X2M7N5B1C0D9EF']);
        $err = $this->json(['success' => false, 'message' => Lang::get('errors.validation'), 'data' => null, 'errors' => ['email' => [Lang::get('validation.gmail', ['attribute' => Lang::field('email')])]], 'code' => 'validation_failed', 'request_id' => '01J9Z3K6Q4V8X2M7N5B1C0D9EF']);
        return <<<MD
## Conventions

**Base URL:** `https://<your-domain>/api/v1` — HTTPS only in production (`security.require_https`). All bodies are JSON (`Content-Type: application/json`, UTF-8) except `POST /uploads` (multipart) and `GET /files/{id}` (raw image).

**Envelope.** Every JSON response — success or error — has the same shape. `message` is always Persian and comes from the central catalog `app/Lang/fa.php`; `code` is a stable English machine code (null on success); `request_id` is echoed in the `X-Request-Id` header and in logs.

```json
$ok
```

```json
$err
```

**Authentication.** `Authorization: Bearer <access_token>`. Access tokens are short-lived JWTs (HS256, default 15 min) bound to a device session; every request re-checks the session, so logout/ban/Owner revocation is effective immediately. Refresh tokens are opaque, stored hashed, single-use and rotated; reuse revokes the session. Users log in only by email OTP; Admins/Owner only by username + password (no OTP, no password recovery).

**Optional request headers:** `X-Device-Id` (stable app install id; used for lockout/abuse scoring), `Idempotency-Key` (8–128 chars `[A-Za-z0-9_-]`; **required** on financial and other non-repeatable endpoints — a replay returns the original response with `Idempotent-Replayed: true`; reusing a key with a different body → 422 `idempotency_key_reused`), `Accept-Language` is ignored (Persian only).

**Money.** All amounts are integers in **Toman** (no decimals, no floats). Percentages are integer **basis points** (`1000` = 10%). Every balance change is an immutable, balanced double-entry ledger journal; corrections are new reversing journals.

**Time.** All timestamps are ISO 8601 UTC (`2026-12-06T10:00:00Z`); clients render them in the display timezone (`Asia/Tehran`, from `GET /system/info`).

**Digits.** Inputs accept Persian/Arabic-Indic digits (normalized server-side). Output digits are Latin by default (setting `app.persian_digits_in_messages` switches message text to Persian digits).

**Pagination.** List endpoints accept `page` (≥1) and `per_page` (1–100, default 20) and return `data.items` plus `data.pagination` `{page, per_page, total, total_pages}`.

**IDs.** Users, rooms, teams, deposits, withdrawals, tickets, files, badges, sessions and notifications are exposed by random public UUIDs (internal auto-increment ids are never exposed to players). Objects the caller may not see return **404** (not 403) to avoid existence leaks.

**Rate limiters** (per IP + account; Owner-configurable in settings group `rate_limits`):

| limiter | max requests | window |
|---|---|---|
$rateRows
**Global errors** (any endpoint): 400 `invalid_json`, 403 `ip_blocked`, 403 `https_required`, 404 `route_not_found`, 405 `method_not_allowed`, 413 `payload_too_large`, 500 `internal_error` (no stack traces/SQL ever leak).

MD;
    }

    private function errorReference(): string
    {
        $rows = array_keys($this->errorCatalog);
        sort($rows);
        $L = ['## Error code reference', '', 'Every error the code can raise (scanned from `app/`), with its Persian message.', '', '| HTTP | code | message key | message (fa) |', '|---|---|---|---|'];
        foreach ($rows as $row) {
            [$st, $code, $key] = explode('|', $row);
            $L[] = "| $st | `$code` | `$key` | " . (Lang::has($key) ? Lang::get($key) : '') . ' |';
        }
        $L[] = '';
        return implode("\n", $L);
    }

    // ------------------------------------------------------------------ OpenAPI

    public function openapi(): array
    {
        $paths = [];
        $envelope = ['type' => 'object', 'required' => ['success', 'message', 'data', 'errors', 'code', 'request_id'], 'properties' => [
            'success' => ['type' => 'boolean'], 'message' => ['type' => 'string', 'description' => 'Persian, from app/Lang/fa.php'],
            'data' => ['nullable' => true], 'errors' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'code' => ['type' => 'string', 'nullable' => true], 'request_id' => ['type' => 'string'],
        ]];
        foreach ($this->sorted() as $g => $items) {
            foreach ($items as [$r, $d]) {
                $mw = $this->middleware($r);
                $path = substr($r['pattern'], strlen('/api/v1'));
                $op = [
                    'tags' => [$g],
                    'summary' => mb_strimwidth($d['summary'], 0, 120, '…'),
                    'description' => $d['summary'] . "\n\nAccess: " . strip_tags(str_replace('**', '', $this->authText($mw))) . (!empty($d['notes']) ? "\n\n" . $d['notes'] : ''),
                    'operationId' => strtolower($r['method']) . str_replace(['/', '{', '}', '-'], ['_', '', '', '_'], $path),
                ];
                if ($mw['auth'] !== []) {
                    $op['security'] = [['bearerAuth' => []]];
                } else {
                    $op['security'] = [];
                }
                if ($mw['perms'] !== []) {
                    $op['x-permissions'] = $mw['perms'];
                }
                if ($mw['owner']) {
                    $op['x-owner-only'] = true;
                }
                $params = [];
                preg_match_all('/\{([a-z_]+)\}/', $path, $pm);
                foreach ($pm[1] as $p) {
                    $params[] = ['name' => $p, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
                }
                foreach ($d['query'] ?? [] as $f => $rule) {
                    $params[] = ['name' => $f, 'in' => 'query', 'required' => str_starts_with($rule, 'required'), 'description' => $rule, 'schema' => ['type' => in_array($f, ['page', 'per_page', 'limit', 'tier_id', 'category_id'], true) ? 'integer' : 'string']];
                }
                if ($mw['idem'] !== null) {
                    $params[] = ['$ref' => '#/components/parameters/IdempotencyKey' . ($mw['idem'] === 'required' ? '' : 'Optional')];
                }
                $params[] = ['$ref' => '#/components/parameters/DeviceId'];
                $op['parameters'] = $params;
                if (!empty($d['body'])) {
                    $props = [];
                    $req = [];
                    foreach ($d['body'] as $f => $rule) {
                        if ($f === '…') {
                            continue;
                        }
                        $props[$f] = ['description' => $rule];
                        if (str_starts_with($rule, 'required') && !str_contains($rule, 'required for') && !str_contains($rule, 'required when') && !str_contains($rule, 'required with') && !str_contains($rule, 'required unless')) {
                            $req[] = $f;
                        }
                    }
                    $schema = ['type' => 'object', 'properties' => (object) $props];
                    if ($req !== []) {
                        $schema['required'] = $req;
                    }
                    $ct = $r['pattern'] === '/api/v1/uploads' ? 'multipart/form-data' : 'application/json';
                    if ($ct === 'multipart/form-data') {
                        $schema['properties'] = ['file' => ['type' => 'string', 'format' => 'binary', 'description' => $d['body']['file']], 'purpose' => ['type' => 'string', 'description' => $d['body']['purpose']]];
                    }
                    $op['requestBody'] = ['required' => true, 'content' => [$ct => ['schema' => $schema]]];
                }
                $status = (string) ($d['status'] ?? 200);
                $responses = [];
                if (!empty($d['raw'])) {
                    $responses[$status] = ['description' => 'Raw image', 'content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
                } else {
                    $responses[$status] = ['description' => $this->msg($d['msg']), 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope'], 'example' => $this->envelope($d, $r['method'], $r['pattern'])]]];
                }
                $errs = [];
                foreach ($d['errors'] ?? [] as $e) {
                    $errs[] = $this->parseError($e);
                }
                foreach (array_merge($errs, $this->autoErrors($mw, $d)) as [$st, $code, $key, $note]) {
                    $s = (string) $st;
                    if ($s === $status) {
                        continue;
                    }
                    $line = "`$code` — " . $this->msg($key) . ($note !== '' ? " ($note)" : '');
                    if (isset($responses[$s])) {
                        $responses[$s]['description'] .= "\n- " . $line;
                    } else {
                        $responses[$s] = ['description' => "- " . $line, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]]];
                    }
                }
                ksort($responses);
                $op['responses'] = $responses;
                $paths[$path][strtolower($r['method'])] = $op;
            }
        }
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'KILLZONE API', 'version' => '1.0.0', 'description' => 'KILLZONE esports backend (Call of Duty Mobile rooms & tournaments). All user-facing messages are Persian. Money is integer Toman. Generated by bin/gen-docs.php; human-readable reference: api.md.'],
            'servers' => [['url' => 'https://example.com/api/v1', 'description' => 'Production (replace host)']],
            'tags' => array_map(fn ($g) => ['name' => $g], array_keys($this->sorted())),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT']],
                'parameters' => [
                    'IdempotencyKey' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_-]+$']],
                    'IdempotencyKeyOptional' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_-]+$']],
                    'DeviceId' => ['name' => 'X-Device-Id', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'maxLength' => 128]],
                ],
                'schemas' => ['Envelope' => $envelope],
            ],
        ];
    }

    public function openapiJson(): string
    {
        return json_encode($this->openapi(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
