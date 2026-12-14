<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** F1.8 gửi phản hồi (kể cả chưa đăng nhập), F1.9 quản lý phản hồi. */
class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Cache::flush();
        RateLimiter::clear('feedback');
    }

    /** Ảnh thật vài byte (container không có GD để sinh ảnh giả). */
    private function img(string $name): UploadedFile
    {
        $b64 = str_ends_with($name, '.jpg')
            ? '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='
            : 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        return UploadedFile::fake()->createWithContent($name, base64_decode($b64));
    }

    public function test_anonymous_feedback_with_images_is_stored_and_notifies_admins(): void
    {
        $admin = $this->makeUser('admin');
        $this->makeUser('admin', ['is_active' => false]);
        $this->makeUser('researcher');

        $id = $this->post('/api/v1/feedbacks', [
            'type' => 'bug', 'content' => 'Bản đồ không tô màu tháng 03/2021', 'page' => '/ban-do?month=2021-03', 'email' => 'nguoixem@example.com',
            'images' => [$this->img('a.png'), $this->img('b.jpg')],
        ], ['Accept' => 'application/json', 'User-Agent' => 'TestBrowser/1.0'])->assertCreated()->assertJsonPath('status', 'new')->json('id');

        $fb = Feedback::findOrFail($id);
        $this->assertNull($fb->user_id);
        $this->assertSame("feedback/{$id}", $fb->image_path);
        $this->assertSame(["feedback/{$id}/1.png", "feedback/{$id}/2.jpg"], $fb->images());
        $this->assertSame('/ban-do?month=2021-03', $fb->meta()['page']);
        $this->assertSame('TestBrowser/1.0', $fb->meta()['user_agent']);
        $this->assertSame(1, Notification::where('type', 'feedback_new')->count(), 'chỉ báo quản trị viên đang hoạt động');
        $this->assertSame($admin->id, Notification::where('type', 'feedback_new')->value('user_id'));
    }

    public function test_logged_in_feedback_records_user_and_validates_files(): void
    {
        $u = $this->actingAsRole('researcher');
        $this->postJson('/api/v1/feedbacks', ['type' => 'idea', 'content' => 'Thêm xuất GeoJSON'])->assertCreated();
        $this->assertSame($u->id, Feedback::first()->user_id);
        $this->assertSame($u->email, Feedback::first()->meta()['email']);

        $this->post('/api/v1/feedbacks', ['type' => 'bug', 'content' => 'Tệp lạ', 'images' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => isset($e['images.0']));
        $this->post('/api/v1/feedbacks', ['type' => 'bug', 'content' => 'Ảnh lớn', 'images' => [$this->img('big.png')->size(6000)]], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $four = array_map(fn ($i) => $this->img("$i.png"), range(1, 4));
        $this->post('/api/v1/feedbacks', ['type' => 'bug', 'content' => 'Bốn ảnh', 'images' => $four], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.images.0', 'Tối đa 3 ảnh.');
        $this->postJson('/api/v1/feedbacks', ['type' => 'other', 'content' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['type', 'content']);
    }

    public function test_rate_limit_five_per_hour_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/feedbacks', ['type' => 'question', 'content' => "Câu hỏi số $i"])->assertCreated();
        }
        $this->postJson('/api/v1/feedbacks', ['type' => 'question', 'content' => 'Câu hỏi thứ sáu'])->assertStatus(429);
        $this->assertSame(5, Feedback::count());
    }

    public function test_admin_filters_updates_and_submitter_is_notified(): void
    {
        $r = $this->makeUser('researcher');
        Sanctum::actingAs($r);
        $this->postJson('/api/v1/feedbacks', ['type' => 'bug', 'content' => 'Lỗi một'])->assertCreated();
        $this->postJson('/api/v1/feedbacks', ['type' => 'idea', 'content' => 'Ý tưởng hai'])->assertCreated();
        Feedback::where('content', 'Lỗi một')->update(['created_at' => '2026-01-05 08:00:00']);
        $bug = Feedback::where('content', 'Lỗi một')->first();

        $this->getJson('/api/v1/feedbacks')->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $this->getJson('/api/v1/feedbacks')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.content', 'Ý tưởng hai');
        $this->getJson('/api/v1/feedbacks?type=bug')->assertJsonPath('total', 1)->assertJsonPath('data.0.user_name', $r->name);
        $this->getJson('/api/v1/feedbacks?from=2026-01-01&to=2026-01-31')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/feedbacks?status=done')->assertJsonPath('total', 0);

        $this->patchJson("/api/v1/feedbacks/{$bug->id}", ['status' => 'in_progress', 'note' => 'Đã tái hiện', 'in_roadmap' => true])->assertOk()
            ->assertJsonPath('status', 'in_progress')->assertJsonPath('note', 'Đã tái hiện')->assertJsonPath('in_roadmap', true)
            ->assertJsonPath('handled_by_name', $admin->name);
        $this->assertSame(0, Notification::where('type', 'feedback_handled')->count(), 'chỉ báo khi xử lý xong');
        $this->patchJson("/api/v1/feedbacks/{$bug->id}", ['status' => 'done'])->assertOk()->assertJsonPath('note', 'Đã tái hiện');
        $this->assertSame(1, Notification::where(['type' => 'feedback_handled', 'user_id' => $r->id])->count());
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'feedback.update', 'target_id' => $bug->id]);
        $this->patchJson("/api/v1/feedbacks/{$bug->id}", ['status' => 'archived'])->assertStatus(422);
    }

    public function test_images_only_for_admin_with_safe_headers(): void
    {
        $id = $this->post('/api/v1/feedbacks', ['type' => 'bug', 'content' => 'Có ảnh', 'images' => [$this->img('s.png')]], ['Accept' => 'application/json'])->json('id');
        $this->actingAsRole('researcher');
        $this->get("/api/v1/feedbacks/{$id}/images/1")->assertStatus(403);
        $this->actingAsRole('admin');
        $res = $this->get("/api/v1/feedbacks/{$id}/images/1")->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->getJson("/api/v1/feedbacks/{$id}/images/2")->assertNotFound();
        $this->getJson('/api/v1/feedbacks')->assertJsonPath('data.0.image_count', 1);
    }
}
