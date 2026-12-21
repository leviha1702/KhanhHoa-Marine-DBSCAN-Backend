<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** F1.10 thông báo trong ứng dụng: chỉ thấy và đánh dấu thông báo của chính mình. */
class NotificationController extends Controller
{
    #[OA\Get(path: '/api/v1/notifications', summary: 'Thông báo của tôi, mới nhất trước', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $q = Notification::where('user_id', $request->user()->id)->orderByDesc('id');

        return Paginated::json($q, $request, fn (Notification $n) => $this->present($n));
    }

    #[OA\Get(path: '/api/v1/notifications/unread-count', summary: 'Số thông báo chưa đọc (biểu tượng chuông)', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: '{count}')])]
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['count' => Notification::where('user_id', $request->user()->id)->whereNull('read_at')->count()]);
    }

    #[OA\Post(path: '/api/v1/notifications/{id}/read', summary: 'Đánh dấu đã đọc', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có hoặc không phải của bạn')])]
    public function read(Request $request, int $notification): JsonResponse
    {
        $n = Notification::where('user_id', $request->user()->id)->findOrFail($notification);
        $n->read_at ??= now();
        $n->save();

        return response()->json($this->present($n));
    }

    #[OA\Post(path: '/api/v1/notifications/read-all', summary: 'Đánh dấu tất cả đã đọc', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'OK')])]
    public function readAll(Request $request): JsonResponse
    {
        Notification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    #[OA\Delete(path: '/api/v1/notifications/{id}', summary: 'Xóa một thông báo của mình (N12)', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có hoặc không phải của bạn')])]
    public function destroy(Request $request, int $notification): JsonResponse
    {
        Notification::where('user_id', $request->user()->id)->findOrFail($notification)->delete();

        return response()->json(['ok' => true]);
    }

    #[OA\Delete(path: '/api/v1/notifications', summary: 'Xóa mọi thông báo đã đọc của mình (N12); thông báo chưa đọc giữ nguyên', tags: ['Thông báo'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: '{deleted}')])]
    public function destroyRead(Request $request): JsonResponse
    {
        $n = Notification::where('user_id', $request->user()->id)->whereNotNull('read_at')->delete();

        return response()->json(['deleted' => $n]);
    }

    /** @return array<string, mixed> */
    private function present(Notification $n): array
    {
        return [
            'id' => $n->id, 'user_id' => $n->user_id, 'type' => $n->type, 'title' => $n->title, 'link' => $n->link,
            'read_at' => $n->read_at?->toIso8601String(), 'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
