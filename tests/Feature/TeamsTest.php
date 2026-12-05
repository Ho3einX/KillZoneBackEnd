<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class TeamsTest extends TestCase
{
    use Factory;

    /** @return array{0: array, 1: string, 2: string} team data, leader token, team public id */
    protected function makeTeam(array $leader, int $size = 2, string $name = 'Alpha'): array
    {
        $t = $this->userToken($leader);
        $r = $this->call('POST', '/api/v1/teams', ['name' => $name, 'size' => $size], $t);
        $this->assertStatus(201, $r);
        $d = $this->json($r)['data'];
        return [$d, $t, $d['id']];
    }

    public function testCreateJoinApproveFlowIsFree(): void
    {
        $leader = $this->createUser();
        $member = $this->createUser();
        [$team, $lt, $tid] = $this->makeTeam($leader, 2);
        $this->assertSame(2, $team['size']);
        $this->assertNotEmpty($team['invite_code']);
        $this->assertTrue($team['is_leader']);

        $mt = $this->userToken($member);
        $r = $this->call('POST', '/api/v1/teams/join', ['invite_code' => strtolower($team['invite_code'])], $mt);
        $this->assertStatus(201, $r);
        $rid = $this->json($r)['data']['request_id'];
        $this->assertStatus(409, $this->call('POST', '/api/v1/teams/join', ['invite_code' => $team['invite_code']], $mt));
        // leader notified
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND type = 'team_join_request'", [$leader['id']]));
        // only the leader approves
        $this->assertStatus(403, $this->call('POST', "/api/v1/teams/$tid/join-requests/$rid/approve", [], $mt));
        $ok = $this->call('POST', "/api/v1/teams/$tid/join-requests/$rid/approve", [], $lt);
        $this->assertStatus(200, $ok);
        $this->assertSame(2, $this->json($ok)['data']['members_count']);
        $this->assertTrue($this->json($ok)['data']['is_full']);
        // no wallet/ledger activity anywhere
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ledger_entries'") ? (int) $this->db->value('SELECT COUNT(*) FROM ledger_entries') : 0);

        // full team rejects more join requests
        $third = $this->createUser();
        $this->assertStatus(422, $this->call('POST', '/api/v1/teams/join', ['invite_code' => $team['invite_code']], $this->userToken($third)));
    }

    public function testInvalidSizesAndRestrictions(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $this->assertStatus(422, $this->call('POST', '/api/v1/teams', ['name' => 'X1', 'size' => 3], $t));
        $this->assertStatus(422, $this->call('POST', '/api/v1/teams', ['name' => 'X1', 'size' => 1], $t));
        [, $adminTok] = $this->createAdmin(['users.view', 'users.restrict']);
        $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/restrictions', ['type' => 'create_teams', 'reason' => 'spam teams'], $adminTok);
        $r = $this->call('POST', '/api/v1/teams', ['name' => 'X2', 'size' => 2], $t);
        $this->assertStatus(403, $r);
        $this->assertSame('restricted', $this->json($r)['code']);
        $this->assertPersian($this->json($r)['message']);
    }

    public function testLeaderOperationsTransferRemoveLeaveDelete(): void
    {
        $leader = $this->createUser();
        $a = $this->createUser();
        $b = $this->createUser();
        [$team, $lt, $tid] = $this->makeTeam($leader, 4, 'Squad1');
        foreach ([$a, $b] as $m) {
            $rid = $this->json($this->call('POST', '/api/v1/teams/join', ['invite_code' => $team['invite_code']], $this->userToken($m)))['data']['request_id'];
            $this->call('POST', "/api/v1/teams/$tid/join-requests/$rid/approve", [], $lt);
        }
        // leader cannot leave
        $this->assertStatus(422, $this->call('POST', "/api/v1/teams/$tid/leave", [], $lt));
        // member removal by leader only
        $this->assertStatus(403, $this->call('DELETE', "/api/v1/teams/$tid/members/" . $b['public_id'], [], $this->userToken($a)));
        $this->assertStatus(200, $this->call('DELETE', "/api/v1/teams/$tid/members/" . $b['public_id'], [], $lt));
        // transfer leadership to A
        $this->assertStatus(200, $this->call('POST', "/api/v1/teams/$tid/transfer-leader", ['user_id' => $a['public_id']], $lt));
        $at = $this->userToken($a);
        // old leader can now leave immediately (default policy)
        $r = $this->call('POST', "/api/v1/teams/$tid/leave", [], $lt);
        $this->assertStatus(200, $r);
        $this->assertSame('left', $this->json($r)['data']['status']);
        // deletion needs exact confirmation and leader authorization
        $this->assertStatus(422, $this->call('DELETE', "/api/v1/teams/$tid", ['confirm_name' => 'wrong'], $at));
        $this->assertStatus(200, $this->call('DELETE', "/api/v1/teams/$tid", ['confirm_name' => 'Squad1'], $at));
        // history preserved
        $this->assertSame('deleted', $this->db->value('SELECT status FROM teams WHERE public_id = ?', [$tid]));
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM team_members tm JOIN teams t ON t.id = tm.team_id WHERE t.public_id = ?', [$tid]));
        // name reusable after deletion
        $this->assertStatus(201, $this->call('POST', '/api/v1/teams', ['name' => 'Squad1', 'size' => 2], $at));
        // active name unique
        $this->assertStatus(409, $this->call('POST', '/api/v1/teams', ['name' => 'Squad1', 'size' => 2], $this->userToken($b)));
    }
}
