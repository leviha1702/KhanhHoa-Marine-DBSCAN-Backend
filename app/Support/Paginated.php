<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Định dạng trang thống nhất với giao diện: {data, total, page, per_page}. */
class Paginated
{
    public static function json(Builder $query, Request $request, callable $map, int $maxPerPage = 100): JsonResponse
    {
        $perPage = max(1, min($maxPerPage, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $p = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => collect($p->items())->map($map)->values(),
            'total' => $p->total(),
            'page' => $p->currentPage(),
            'per_page' => $p->perPage(),
        ]);
    }
}
