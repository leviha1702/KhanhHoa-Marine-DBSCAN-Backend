<?php

namespace App\Services\Queue;

use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;

/**
 * N6: diễn giải một dòng failed_jobs cho quản trị viên: việc gì (tiếng Việt), làm cho đối tượng nào,
 * vì sao lỗi, nên làm gì. Dòng lỗi gốc giữ ở "error" (bỏ đường dẫn tệp) để xem khi cần.
 * Đọc tham số job bằng regex trên chuỗi serialize, không unserialize (không dựng lại đối tượng từ dữ liệu hàng đợi).
 */
class FailedJobExplainer
{
    private const LABELS = [
        'DownloadCopernicusJob' => 'Tải dữ liệu từ Copernicus',
        'ImportDatasetJob' => 'Nhập dữ liệu vào CSDL',
        'BuildNetworkJob' => 'Dựng mạng lưới ô',
        'RunDbscanJob' => 'Chạy phân cụm',
        'FinalizeBatchJob' => 'Tổng kết lô chạy hàng loạt',
        'GenerateReportJob' => 'Xuất báo cáo',
    ];

    private const METHODS = ['baseline' => 'DBSCAN nền', 'spatial' => 'DBSCAN có không gian', 'network' => 'DBSCAN cải tiến', 'network_adaptive' => 'DBSCAN cải tiến (ε thích nghi)'];

    /** @return array{job_label: string, target: string|null, reason: string, hint: string|null, error: string} */
    public static function explain(?string $payload, string $exception): array
    {
        $p = json_decode((string) $payload, true) ?: [];
        $class = class_basename((string) ($p['displayName'] ?? ''));
        $args = self::args((string) ($p['data']['command'] ?? ''));
        $first = (string) strtok($exception, "\n");
        [$reason, $hint] = self::reason($first, $class, (int) ($args['timeout'] ?? $p['timeout'] ?? 0));

        return [
            'job_label' => self::LABELS[$class] ?? ($class ?: 'Job không rõ'),
            'target' => self::target($class, $args),
            'reason' => $reason,
            'hint' => $hint,
            'error' => mb_substr((string) preg_replace('/ in \/\S+:\d+$/', '', $first), 0, 500),
        ];
    }

    /** @return array<string, int|string> thuộc tính kiểu số/chuỗi của job, vd. regionId => 37 */
    private static function args(string $serialized): array
    {
        preg_match_all('/s:\d+:"(\w+)";(?:i:(-?\d+)|s:\d+:"([^"]*)")/', $serialized, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[$x[1]] = ($x[2] ?? '') !== '' ? (int) $x[2] : ($x[3] ?? '');
        }

        return $out;
    }

    /** @param array<string, int|string> $a */
    private static function target(string $class, array $a): ?string
    {
        $region = fn (?int $id) => $id ? (($r = Region::withTrashed()->find($id)) ? $r->name.($r->trashed() ? ' (đã xóa)' : '') : "vùng #{$id}") : null;
        $mm = fn ($m) => preg_match('/^(\d{4})-(\d{2})$/', (string) $m, $x) ? "{$x[2]}/{$x[1]}" : (string) $m;
        $months = fn ($from, $to) => $from === $to ? 'tháng '.$mm($from) : 'tháng '.$mm($from).' đến '.$mm($to);

        return match ($class) {
            'DownloadCopernicusJob' => trim(($region((int) ($a['regionId'] ?? 0)) ?? '').', '.$months($a['from'] ?? '?', $a['to'] ?? '?'), ', '),
            'ImportDatasetJob' => ($v = DatasetVersion::find($a['versionId'] ?? 0))
                ? "phiên bản {$v->code} của {$region($v->region_id)}" : 'phiên bản dữ liệu #'.($a['versionId'] ?? '?').' (đã xóa)',
            'BuildNetworkJob' => ($n = GridNetwork::find($a['networkId'] ?? 0))
                ? "mạng lưới #{$n->id} ({$n->connectivity} hướng, h={$n->h}) của {$region($n->region_id)}" : 'mạng lưới #'.($a['networkId'] ?? '?').' (đã xóa)',
            'RunDbscanJob' => ($r = ClusteringRun::with('datasetVersion:id,region_id')->find($a['runId'] ?? 0))
                ? 'lần chạy #'.$r->id.' · '.(self::METHODS[$r->method] ?? $r->method).', tháng '.$mm($r->month).', '.$region($r->datasetVersion?->region_id)
                : 'lần chạy #'.($a['runId'] ?? '?').' (đã xóa)',
            'FinalizeBatchJob' => 'lô #'.($a['batchId'] ?? '?'),
            'GenerateReportJob' => 'báo cáo #'.($a['reportId'] ?? '?'),
            default => null,
        };
    }

    /** @return array{0: string, 1: string|null} [nguyên nhân, cách xử lý] */
    private static function reason(string $e, string $class, int $timeout): array
    {
        $python = in_array($class, ['DownloadCopernicusJob', 'RunDbscanJob', 'FinalizeBatchJob', 'ImportDatasetJob'], true);

        return match (true) {
            str_contains($e, 'ProcessTimedOutException') => [
                'Chạy quá thời gian cho phép'.(preg_match('/timeout of (\d+)/', $e, $m) ? " ({$m[1]} giây)" : '').' nên bị dừng.',
                $class === 'DownloadCopernicusJob'
                    ? 'Máy chủ Copernicus phản hồi chậm hoặc khoảng tải quá lớn. Thử lại với ít tháng hơn, hoặc thử lại sau.'
                    : 'Dữ liệu lớn hoặc máy đang bận. Thử lại khi hàng đợi vắng; vẫn lỗi thì giảm phạm vi (ít tháng, vùng nhỏ hơn).',
            ],
            str_contains($e, 'MaxAttemptsExceededException'), str_contains($e, 'TimeoutExceededException'),
            str_contains($e, 'has been attempted too many times'), str_contains($e, 'has timed out') => [
                'Job bị ngắt giữa chừng'.($timeout ? " (quá {$timeout} giây hoặc worker khởi động lại khi đang chạy)" : ' (quá thời gian hoặc worker khởi động lại khi đang chạy)').'.',
                'Kiểm tra worker còn chạy (docker compose ps) rồi chạy lại việc này.',
            ],
            str_contains($e, 'ProcessFailedException'), str_contains($e, 'Python') => [
                'Tiến trình Python báo lỗi'.($python ? ' khi xử lý dữ liệu' : '').'.',
                $class === 'DownloadCopernicusJob' ? 'Kiểm tra tài khoản Copernicus trong .env và khoảng tháng; xem chi tiết kỹ thuật bên dưới.' : 'Xem chi tiết kỹ thuật bên dưới; lỗi lặp lại thì báo người phát triển.',
            ],
            str_contains($e, 'ModelNotFoundException') => [
                'Đối tượng của job đã bị xóa trước khi job chạy.',
                'Không cần làm gì nếu việc xóa là cố ý.',
            ],
            str_contains($e, 'QueryException'), str_contains($e, 'PDOException') => [
                'Lỗi khi ghi hoặc đọc cơ sở dữ liệu.',
                'Kiểm tra MySQL còn chạy và còn dung lượng, rồi chạy lại.',
            ],
            str_contains($e, 'RedisException'), str_contains($e, 'Connection refused'), str_contains($e, 'S3'), str_contains($e, 'Aws\\') => [
                'Mất kết nối tới Redis hoặc MinIO.',
                'Kiểm tra các dịch vụ redis, minio (docker compose ps) rồi chạy lại.',
            ],
            default => ['Lỗi khác trong khi chạy job.', 'Xem chi tiết kỹ thuật bên dưới; lỗi lặp lại thì báo người phát triển.'],
        };
    }
}
