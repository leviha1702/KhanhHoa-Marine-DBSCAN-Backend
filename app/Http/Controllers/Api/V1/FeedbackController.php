<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Feedback;
use App\Models\Notification;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** F1.8 gửi phản hồi (mọi người, kể cả chưa đăng nhập), F1.9 quản lý phản hồi (quản trị viên). */
class FeedbackController extends Controller
{
    private const STATUS_LABEL = ['new' => 'Mới', 'in_progress' => 'Đang xử lý', 'done' => 'Đã xử lý', 'rejected' => 'Không xử lý'];

    #[OA\Post(path: '/api/v1/feedbacks', summary: 'F1.8 gửi phản hồi (multipart; tối đa 3 ảnh PNG/JPG/WebP, mỗi ảnh ≤ 5 MB; 5 lần/giờ/IP)', tags: ['Phản hồi'],
        responses: [new OA\Response(response: 201, description: '{id, status}'), new OA\Response(response: 422, description: 'Sai dữ liệu hoặc tệp'), new OA\Response(response: 429, description: 'Quá 5 phản hồi/giờ')])]
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'type' => ['required', Rule::in(Feedback::TYPES)],
            'content' => ['required', 'string', 'min:5', 'max:5000'],
            'page' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['file', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:5120'],
        ], [
            'content.required' => 'Nhập nội dung phản hồi.', 'content.min' => 'Nội dung tối thiểu 5 ký tự.',
            'images.max' => 'Tối đa 3 ảnh.', 'images.*.mimes' => 'Chỉ nhận ảnh PNG, JPG hoặc WebP.', 'images.*.mimetypes' => 'Chỉ nhận ảnh PNG, JPG hoặc WebP.',
            'images.*.max' => 'Mỗi ảnh tối đa 5 MB.',
        ]);
        $user = $request->user('sanctum');
        $images = $request->file('images', []);

        $fb = DB::transaction(function () use ($d, $user, $images) {
            $fb = Feedback::create(['user_id' => $user?->id, 'type' => $d['type'], 'content' => trim($d['content']), 'status' => 'new']);
            if ($images) {
                $dir = "feedback/{$fb->id}";
                foreach (array_values($images) as $i => $file) {
                    Storage::disk('s3')->putFileAs($dir, $file, ($i + 1).'.'.strtolower($file->extension() ?: 'png'));
                }
                $fb->update(['image_path' => $dir]);
            }

            return $fb;
        });
        $fb->putMeta([
            'page' => mb_substr($d['page'] ?? '/', 0, 255), 'email' => $d['email'] ?? $user?->email,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'note' => null, 'in_roadmap' => false,
        ]);
        $typeLabel = ['bug' => 'Báo lỗi', 'idea' => 'Góp ý', 'question' => 'Câu hỏi'][$fb->type];
        foreach (User::where('role', 'admin')->where('is_active', true)->pluck('id') as $adminId) {
            Notification::send($adminId, 'feedback_new', "{$typeLabel} mới #{$fb->id}: ".mb_substr($fb->content, 0, 80), '/app/quan-tri/phan-hoi?id='.$fb->id);
        }

        return response()->json(['id' => $fb->id, 'status' => $fb->status], 201);
    }

    #[OA\Get(path: '/api/v1/feedbacks', summary: 'F1.9 danh sách phản hồi, mới nhất trước', tags: ['Phản hồi'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'type', in: 'query', schema: new OA\Schema(type: 'string', enum: Feedback::TYPES)),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: Feedback::STATUSES)),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'type' => ['nullable', Rule::in(Feedback::TYPES)], 'status' => ['nullable', Rule::in(Feedback::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $q = Feedback::query()->with(['user:id,name,email', 'handler:id,name'])->orderByDesc('created_at')->orderByDesc('id')
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'));

        return Paginated::json($q, $request, fn (Feedback $fb) => $this->present($fb));
    }

    #[OA\Patch(path: '/api/v1/feedbacks/{id}', summary: 'F1.9 đổi loại, trạng thái, ghi chú, cờ "Đưa vào roadmap"', tags: ['Phản hồi'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Phản hồi sau khi sửa')])]
    public function update(Request $request, Feedback $feedback): JsonResponse
    {
        $d = $request->validate([
            'type' => ['sometimes', Rule::in(Feedback::TYPES)], 'status' => ['sometimes', Rule::in(Feedback::STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'], 'in_roadmap' => ['sometimes', 'boolean'],
        ]);
        $before = $feedback->status;
        $feedback->fill(array_intersect_key($d, array_flip(['type', 'status'])));
        if (isset($d['status']) && $d['status'] !== $before) {
            $feedback->handled_by = $request->user()->id;
        }
        $feedback->save();
        $meta = array_intersect_key($d, array_flip(['note', 'in_roadmap']));
        if (isset($d['status']) && $d['status'] !== $before) {
            $meta['handled_at'] = now()->toIso8601String();
        }
        if ($meta) {
            $feedback->putMeta($meta);
        }
        AuditLogger::log($request->user()->id, 'feedback.update', 'feedback', $feedback->id);
        if ($feedback->user_id && $feedback->status !== $before && in_array($feedback->status, ['done', 'rejected'], true)) {
            Notification::send($feedback->user_id, 'feedback_handled', "Phản hồi #{$feedback->id} của bạn: ".self::STATUS_LABEL[$feedback->status], null);
        }

        return response()->json($this->present($feedback->load(['user:id,name,email', 'handler:id,name'])));
    }

    #[OA\Get(path: '/api/v1/feedbacks/{id}/images/{n}', summary: 'Ảnh thứ n (1-3) của phản hồi, chỉ quản trị viên', tags: ['Phản hồi'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Ảnh'), new OA\Response(response: 404, description: 'Không có ảnh')])]
    public function image(Feedback $feedback, int $n): StreamedResponse|JsonResponse
    {
        $path = $feedback->images()[$n - 1] ?? null;
        if (! $path) {
            return response()->json(['message' => 'Không có ảnh.'], 404);
        }
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return Storage::disk('s3')->response($path, basename($path), [
            'Content-Type' => $mime, 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    #[OA\Delete(path: '/api/v1/feedbacks/{id}', summary: 'Xóa phản hồi (N12): xóa hẳn kèm ảnh trên MinIO', tags: ['Phản hồi'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK')])]
    public function destroy(Request $request, Feedback $feedback): JsonResponse
    {
        if ($feedback->image_path) {
            Storage::disk('s3')->deleteDirectory($feedback->image_path);
        }
        $feedback->delete();
        Cache::forget("feedback:{$feedback->id}:meta");
        AuditLogger::log($request->user()->id, 'feedback.delete', 'feedback', $feedback->id);

        return response()->json(['ok' => true]);
    }

    private function present(Feedback $fb): array
    {
        $m = $fb->meta();

        return [
            'id' => $fb->id, 'user_id' => $fb->user_id, 'user_name' => $fb->user?->name, 'email' => $m['email'] ?? $fb->user?->email,
            'handled_by' => $fb->handled_by, 'handled_by_name' => $fb->handler?->name, 'handled_at' => $m['handled_at'] ?? null,
            'type' => $fb->type, 'content' => $fb->content, 'status' => $fb->status,
            'page' => $m['page'] ?? null, 'user_agent' => $m['user_agent'] ?? null, 'note' => $m['note'] ?? null, 'in_roadmap' => (bool) ($m['in_roadmap'] ?? false),
            'image_count' => count($fb->images()), 'created_at' => $fb->created_at?->toIso8601String(),
        ];
    }
}
