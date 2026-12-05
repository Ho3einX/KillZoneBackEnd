<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class UploadsTest extends TestCase
{
    use Factory;

    private function tmpFile(string $content): string
    {
        $p = tempnam(sys_get_temp_dir(), 'kzup');
        file_put_contents($p, $content);
        return $p;
    }

    private function upload(string $token, string $purpose, string $path): \App\Core\Response
    {
        $req = new \App\Core\Request('POST', '/api/v1/uploads', [], ['purpose' => $purpose], ['authorization' => 'Bearer ' . $token, 'content-type' => 'multipart/form-data'], ['file' => ['name' => 'evil.php.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]], ['REMOTE_ADDR' => '203.0.113.10']);
        return $this->app->handle($req);
    }

    private function jpegWithExif(): string
    {
        $img = imagecreatetruecolor(20, 20);
        $p = tempnam(sys_get_temp_dir(), 'kzjpg');
        imagejpeg($img, $p);
        // inject an APP1 "Exif" segment with a marker string after SOI
        $data = file_get_contents($p);
        $payload = "Exif\0\0" . 'GPS-SECRET-LOCATION<?php system($_GET[1]); ?>';
        $seg = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        file_put_contents($p, substr($data, 0, 2) . $seg . substr($data, 2));
        return $p;
    }

    public function testValidImageIsReencodedAndMetadataStripped(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $src = $this->jpegWithExif();
        $this->assertStringContainsString('GPS-SECRET', file_get_contents($src));
        $r = $this->upload($t, 'receipt', $src);
        $this->assertStatus(201, $r);
        $d = $this->json($r)['data'];
        $this->assertSame('image/jpeg', $d['mime']);
        $this->assertSame('private', $d['visibility']);
        $row = $this->db->one('SELECT * FROM files WHERE public_id = ?', [$d['id']]);
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}/[0-9a-f]{32}\.jpg$#', $row['storage_path'], 'random server-side name, client name ignored');
        $stored = file_get_contents(sys_get_temp_dir() . '/kz-test/uploads/' . $row['storage_path']);
        $this->assertStringNotContainsString('GPS-SECRET', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
    }

    public function testRejectsNonImagesPolyglotsSvgAndOversize(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $cases = [
            '<?php echo 1; ?>',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            '<html><body>x</body></html>',
            "PK\x03\x04zipcontent",
            "GIF89a\x01\x00\x01\x00\x00\x00\x00;",
        ];
        foreach ($cases as $c) {
            $r = $this->upload($t, 'receipt', $this->tmpFile($c));
            $this->assertContains($r->status, [415, 422], 'should reject: ' . substr($c, 0, 10));
            $this->assertPersian($this->json($r)['message']);
        }
        // fake PNG header with garbage body
        $this->assertContains($this->upload($t, 'receipt', $this->tmpFile("\x89PNG\r\n\x1a\n" . str_repeat('A', 100)))->status, [415, 422]);
        $this->setting('uploads', ['max_kb' => 1]);
        $big = imagecreatetruecolor(300, 300);
        for ($i = 0; $i < 3000; $i++) {
            imagesetpixel($big, random_int(0, 299), random_int(0, 299), random_int(0, 0xFFFFFF));
        }
        $p = tempnam(sys_get_temp_dir(), 'kzbig');
        imagepng($big, $p);
        $this->assertStatus(422, $this->upload($t, 'receipt', $p));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM files'));
    }

    public function testPurposeAuthorization(): void
    {
        $u = $this->createUser();
        $img = imagecreatetruecolor(4, 4);
        $p = tempnam(sys_get_temp_dir(), 'kzp');
        imagepng($img, $p);
        $this->assertStatus(403, $this->upload($this->userToken($u), 'banner', $p));
        [, $noPerm] = $this->createAdmin(['users.view']);
        $this->assertStatus(403, $this->upload($noPerm, 'banner', $p));
        [, $bm] = $this->createAdmin(['banners.manage']);
        $r = $this->upload($bm, 'banner', $p);
        $this->assertStatus(201, $r);
        $this->assertSame('public', $this->json($r)['data']['visibility']);
        $this->assertStatus(422, $this->upload($bm, 'nonsense', $p));
    }

    public function testPrivateFileAuthorizationAndSignedLinks(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $fid = $this->receipt($owner);
        $ot = $this->userToken($owner);
        $this->assertStatus(200, $this->call('GET', "/api/v1/files/$fid", [], $ot));
        $this->assertStatus(404, $this->call('GET', "/api/v1/files/$fid", [], $this->userToken($other)), 'IDOR blocked');
        $this->assertStatus(404, $this->call('GET', "/api/v1/files/$fid"), 'anonymous blocked');
        [, $fin] = $this->createAdmin(['deposits.review']);
        [, $sup] = $this->createAdmin(['tickets.view']);
        $this->assertStatus(200, $this->call('GET', "/api/v1/files/$fid", [], $fin));
        $this->assertStatus(404, $this->call('GET', "/api/v1/files/$fid", [], $sup));
        $link = $this->json($this->call('GET', "/api/v1/files/$fid/link", [], $ot))['data'];
        $this->assertStatus(404, $this->call('GET', "/api/v1/files/$fid/link", [], $this->userToken($other)));
        $resp = $this->call('GET', $link['url']);
        $this->assertStatus(200, $resp);
        $this->assertSame('image/png', $resp->headers['Content-Type']);
        $this->assertSame('nosniff', $resp->headers['X-Content-Type-Options']);
        $this->assertStatus(403, $this->call('GET', preg_replace('/sig=[0-9a-f]+/', 'sig=' . str_repeat('0', 64), $link['url'])));
        \App\Core\Clock::freeze(\App\Core\Clock::now()->modify('+10 minutes'));
        $this->assertStatus(403, $this->call('GET', $link['url']), 'link expired');
    }

    public function testDepositRequiresOwnReceiptAndDuplicateReceiptRejected(): void
    {
        $u = $this->createUser();
        $v = $this->createUser();
        $t = $this->userToken($u);
        $foreign = $this->receipt($v);
        $this->assertStatus(404, $this->call('POST', '/api/v1/deposits', ['amount' => 20000, 'transfer_reference' => 'REF-1', 'receipt_file_id' => $foreign], $t, $this->idem()));
        $mine = $this->receipt($u);
        $this->assertStatus(201, $this->call('POST', '/api/v1/deposits', ['amount' => 20000, 'transfer_reference' => 'REF-2', 'receipt_file_id' => $mine], $t, $this->idem()));
        $this->assertStatus(409, $this->call('POST', '/api/v1/deposits', ['amount' => 20000, 'transfer_reference' => 'REF-3', 'receipt_file_id' => $mine], $t, $this->idem()), 'same receipt twice');
    }

    public function testTicketAttachmentsAndRoomImageValidation(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $cat = (int) $this->db->value('SELECT id FROM ticket_categories LIMIT 1');
        $receipt = $this->receipt($u);
        $this->assertStatus(422, $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'abc', 'body' => 'x', 'attachments' => [$receipt]], $t), 'receipt cannot be used as ticket attachment');
        $att = $this->imageFile('user', (int) $u['id'], 'ticket');
        $r = $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'abc', 'body' => 'x', 'attachments' => [$att]], $t);
        $this->assertStatus(201, $r);
        [, $sup] = $this->createAdmin(['tickets.view']);
        $this->assertStatus(200, $this->call('GET', "/api/v1/files/$att", [], $sup));
        // private files can't be used as public room images
        $this->expectException(\App\Core\ValidationException::class);
        $this->makeRoom(['image_file_id' => $receipt]);
    }
}
