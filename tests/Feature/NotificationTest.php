<?php

namespace Tests\Feature;

use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F1.10 thông báo trong ứng dụng. */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_unread_count_read_and_read_all_only_own(): void
    {
        $me = $this->actingAsRole('researcher');
        $other = $this->makeUser('researcher');
        $a = Notification::send($me->id, 'batch_done', 'Lô #1 xong', '/app/lo');
        Notification::send($me->id, 'run_failed', 'Lần chạy #2 lỗi', '/app/lan-chay/2');
        $foreign = Notification::send($other->id, 'batch_done', 'Của người khác');

        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.title', 'Lần chạy #2 lỗi');
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('count', 2);

        $this->postJson("/api/v1/notifications/{$a->id}/read")->assertOk()->assertJsonPath('id', $a->id);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('count', 1);
        $this->postJson("/api/v1/notifications/{$foreign->id}/read")->assertStatus(404);

        $this->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('count', 0);
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_roles(): void
    {
        $this->getJson('/api/v1/notifications')->assertStatus(401);
        $this->actingAsRole('viewer');
        $this->getJson('/api/v1/notifications/unread-count')->assertStatus(403);
        $this->actingAsRole('admin');
        $this->getJson('/api/v1/notifications/unread-count')->assertOk();
    }
}
