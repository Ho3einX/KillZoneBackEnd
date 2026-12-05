<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Rooms\AdminRoomController;
use App\Modules\Rooms\RoomController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1', 'middleware' => ['auth:user', 'maintenance', 'module:rooms']], function (Router $r) {
        $r->get('/rooms', [RoomController::class, 'index'], ['rate:search']);
        $r->get('/rooms/{id}', [RoomController::class, 'show'], ['rate:public']);
        $r->get('/rooms/{id}/slots', [RoomController::class, 'slots'], ['rate:public']);
        $r->post('/rooms/{id}/register', [RoomController::class, 'register'], ['rate:financial', 'idem']);
        $r->post('/rooms/{id}/leave', [RoomController::class, 'leave'], ['rate:financial', 'idem']);
        $r->post('/rooms/{id}/slots/move', [RoomController::class, 'move'], ['rate:public']);
        $r->post('/rooms/{id}/team-registrations', [RoomController::class, 'teamRegistration'], ['rate:financial', 'idem']);
        $r->post('/rooms/{id}/invitations', [RoomController::class, 'inviteMember'], ['rate:public']);
        $r->get('/room-invitations', [RoomController::class, 'myInvitations'], ['rate:public']);
        $r->post('/room-invitations/{id}/accept', [RoomController::class, 'acceptInvitation'], ['rate:financial', 'idem']);
        $r->post('/room-invitations/{id}/reject', [RoomController::class, 'rejectInvitation'], ['rate:public']);
        $r->get('/me/rooms', [RoomController::class, 'myRooms'], ['rate:public']);
    });

    $r->group(['prefix' => '/api/v1/admin/rooms', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('', [AdminRoomController::class, 'index'], ['perm:rooms.view']);
        $r->post('', [AdminRoomController::class, 'store'], ['perm:rooms.create']);
        $r->get('/{id}', [AdminRoomController::class, 'show'], ['perm:rooms.view']);
        $r->patch('/{id}', [AdminRoomController::class, 'update'], ['perm:rooms.update']);
        $r->post('/{id}/publish', [AdminRoomController::class, 'publish'], ['perm:rooms.update']);
        $r->post('/{id}/lock', [AdminRoomController::class, 'lock'], ['perm:rooms.start']);
        $r->post('/{id}/start', [AdminRoomController::class, 'start'], ['perm:rooms.start']);
        $r->post('/{id}/complete', [AdminRoomController::class, 'complete'], ['perm:rooms.start']);
        $r->post('/{id}/cancel', [AdminRoomController::class, 'cancel'], ['perm:rooms.cancel', 'idem']);
        $r->get('/{id}/slots', [AdminRoomController::class, 'slots'], ['perm:rooms.view']);
        $r->get('/{id}/participants', [AdminRoomController::class, 'participants'], ['perm:rooms.view']);
        $r->post('/{id}/participants/{uid}/remove', [AdminRoomController::class, 'removeParticipant'], ['perm:rooms.manage_participants', 'idem']);
        $r->post('/{id}/invitations', [AdminRoomController::class, 'invite'], ['perm:rooms.update']);
    });
};
