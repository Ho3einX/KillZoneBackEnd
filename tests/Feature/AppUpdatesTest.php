<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class AppUpdatesTest extends TestCase
{
    use Factory;

    private function release(string $token, array $over = []): array
    {
        $r = $this->call('POST', '/api/v1/admin/app-releases', $over + [
            'version_name' => '1.0.' . ($over['build_number'] ?? 1),
            'build_number' => 1,
            'release_notes' => 'رفع اشکال‌ها',
            'download_url' => 'https://dl.example.com/killzone.apk',
        ], $token);
        $this->assertStatus(201, $r);
        return $this->json($r)['data'];
    }

    private function check(int $build, string $platform = 'android'): array
    {
        $r = $this->call('GET', "/api/v1/app/update?platform=$platform&build=$build");
        $this->assertStatus(200, $r);
        return $this->json($r)['data'];
    }

    public function testNoReleasesMeansNoUpdate(): void
    {
        $d = $this->check(5);
        $this->assertFalse($d['update_available']);
        $this->assertFalse($d['mandatory']);
        $this->assertNull($d['latest']);
        $this->assertSame([], $d['changelog']);
    }

    public function testOptionalUpdateWithChangelogOfSkippedReleases(): void
    {
        [, $mgr] = $this->createAdmin(['app_releases.manage']);
        $this->release($mgr, ['build_number' => 10]);
        $this->release($mgr, ['build_number' => 11, 'release_notes' => 'یازده']);
        $this->release($mgr, ['build_number' => 12, 'release_notes' => 'دوازده', 'sha256' => str_repeat('AB', 32), 'file_size' => 1234]);
        $d = $this->check(10);
        $this->assertTrue($d['update_available']);
        $this->assertFalse($d['mandatory']);
        $this->assertSame(12, $d['latest']['build_number']);
        $this->assertSame(str_repeat('ab', 32), $d['latest']['sha256']);
        $this->assertSame([12, 11], array_column($d['changelog'], 'build_number'));
        $this->assertArrayNotHasKey('published', $d['latest'], 'staff fields stay out of the public payload');

        $same = $this->check(12);
        $this->assertFalse($same['update_available']);
        $this->assertSame(12, $same['latest']['build_number']);
        $this->assertFalse($this->check(13)['update_available']);
    }

    public function testMandatoryBySkippedFlagOrMinimumBuild(): void
    {
        [, $mgr] = $this->createAdmin(['app_releases.manage']);
        $this->release($mgr, ['build_number' => 20, 'is_mandatory' => true]);
        $this->release($mgr, ['build_number' => 21]);
        $this->assertTrue($this->check(19)['mandatory'], 'a skipped mandatory release forces the update');
        $this->assertFalse($this->check(20)['mandatory'], 'already past the mandatory build');

        $this->release($mgr, ['build_number' => 22, 'min_supported_build' => 21]);
        $this->assertTrue($this->check(20)['mandatory'], 'below min_supported_build');
        $this->assertFalse($this->check(21)['mandatory']);
    }

    public function testDraftsArchivedAndOtherPlatformsAreHidden(): void
    {
        [, $mgr] = $this->createAdmin(['app_releases.manage']);
        $live = $this->release($mgr, ['build_number' => 30]);
        $draft = $this->release($mgr, ['build_number' => 31, 'published' => false, 'is_mandatory' => true]);
        $this->release($mgr, ['build_number' => 40, 'platform' => 'ios']);
        $d = $this->check(1);
        $this->assertSame(30, $d['latest']['build_number']);
        $this->assertFalse($d['mandatory'], 'an unpublished mandatory draft does not count');

        $this->assertStatus(200, $this->call('PATCH', "/api/v1/admin/app-releases/{$draft['id']}", ['published' => true], $mgr));
        $this->assertSame(31, $this->check(1)['latest']['build_number']);
        $this->assertTrue($this->check(1)['mandatory']);

        $this->assertStatus(200, $this->call('DELETE', "/api/v1/admin/app-releases/{$draft['id']}", [], $mgr));
        $this->assertSame(30, $this->check(1)['latest']['build_number']);
        $this->assertSame(40, $this->check(1, 'ios')['latest']['build_number']);
        $this->assertSame($live['id'], $this->check(1)['latest']['id']);
    }

    public function testValidationAndPermissions(): void
    {
        [, $mgr] = $this->createAdmin(['app_releases.manage']);
        [, $other] = $this->createAdmin(['banners.manage']);
        $base = ['version_name' => '2.0.0', 'build_number' => 50, 'release_notes' => 'نسخه جدید', 'download_url' => 'https://dl.example.com/a.apk'];
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/app-releases', $base, $other));
        $this->assertStatus(401, $this->call('POST', '/api/v1/admin/app-releases', $base));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/app-releases', ['download_url' => 'http://dl.example.com/a.apk'] + $base, $mgr));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/app-releases', ['download_url' => 'javascript:alert(1)'] + $base, $mgr));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/app-releases', ['sha256' => 'nothex'] + $base, $mgr));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/app-releases', ['min_supported_build' => 51] + $base, $mgr));
        $this->assertStatus(201, $this->call('POST', '/api/v1/admin/app-releases', $base, $mgr));
        $dup = $this->call('POST', '/api/v1/admin/app-releases', $base, $mgr);
        $this->assertStatus(409, $dup);
        $this->assertPersian($this->json($dup)['message']);
        $this->assertStatus(422, $this->call('GET', '/api/v1/app/update?platform=android'));
        $this->assertStatus(422, $this->call('GET', '/api/v1/app/update?platform=windows&build=1'));
        $this->assertSame(1, $this->json($this->call('GET', '/api/v1/admin/app-releases', [], $mgr))['data']['pagination']['total']);
    }

    public function testUpdateCheckWorksDuringMaintenance(): void
    {
        [, $mgr] = $this->createAdmin(['app_releases.manage']);
        $this->release($mgr, ['build_number' => 60, 'is_mandatory' => true]);
        $this->setting('maintenance', ['enabled' => true]);
        $this->assertTrue($this->check(59)['mandatory']);
    }
}
