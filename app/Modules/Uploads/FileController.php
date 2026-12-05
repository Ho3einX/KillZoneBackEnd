<?php

declare(strict_types=1);

namespace App\Modules\Uploads;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Modules\Sessions\TokenService;

final class FileController
{
    public function __construct(private readonly FileService $files, private readonly TokenService $tokens)
    {
    }

    public function upload(Request $r): Response
    {
        $v = Validator::validate(['purpose' => $r->input('purpose')], ['purpose' => 'required|in:' . implode(',', array_keys(FileService::PURPOSES))]);
        $file = $r->files['file'] ?? null;
        if (!is_array($file) || is_array($file['tmp_name'] ?? null)) {
            throw ApiException::unprocessable('uploads.missing');
        }
        return Response::created('uploads.uploaded', $this->files->upload($r->auth, $v['purpose'], $file));
    }

    public function link(Request $r): Response
    {
        $f = $this->files->find((string) $r->param('id'));
        if (!$this->files->canView($r->auth, $f)) {
            throw ApiException::notFound();
        }
        return Response::ok('uploads.link', $this->files->signedLink($f));
    }

    /**
     * Stream a file: public images to anyone; private files to an authorized
     * bearer token OR a valid short-lived signed link.
     */
    public function show(Request $r): Response
    {
        $f = $this->files->find((string) $r->param('id'));
        $allowed = $f['visibility'] === 'public';
        if (!$allowed && $r->queryParam('sig') !== null) {
            $allowed = $this->files->verifySignature($f['public_id'], (string) $r->queryParam('exp', ''), (string) $r->queryParam('sig'));
            if (!$allowed) {
                throw new ApiException('uploads.link_invalid', 403, [], [], 'link_invalid');
            }
        }
        if (!$allowed && ($token = $r->bearerToken())) {
            $auth = $this->tokens->authenticate($token);
            $allowed = $this->files->canView($auth, $f);
        }
        if (!$allowed) {
            throw ApiException::notFound();
        }
        $resp = Response::file($this->files->absolutePath($f), $f['mime'], $f['public_id']);
        if ($f['visibility'] === 'private') {
            $resp->headers['Cache-Control'] = 'private, no-store';
        }
        return $resp;
    }
}
