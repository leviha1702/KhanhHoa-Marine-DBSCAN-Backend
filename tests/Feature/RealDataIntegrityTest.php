<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Observation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Toàn vẹn dữ liệu với tệp thật data/copernicus/khanh_hoa_2020_2024.csv (gắn vào container ở /data):
 * đúng 1.076 ô, 64.560 số đo; nhập lần hai không sinh dòng trùng; mạng 4 hướng có 1.076 nút.
 */
#[Group('real-data')]
class RealDataIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const CSV = '/data/copernicus/khanh_hoa_2020_2024.csv';

    public function test_real_csv_import_twice_and_network(): void
    {
        if (! is_readable(self::CSV)) {
            $this->markTestSkipped('Không thấy '.self::CSV.' (chạy test trong container của repo INfra).');
        }
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();

        foreach ([1, 2] as $round) {
            $file = new UploadedFile(self::CSV, 'khanh_hoa_2020_2024.csv', 'text/csv', null, true);
            $p = $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => $file], ['Accept' => 'application/json'])->assertOk();
            $p->assertJsonPath('total_rows', 64560)->assertJsonPath('valid_rows', 64560)->assertJsonPath('cells', 1076)->assertJsonPath('months', 60);
            $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => $p->json('upload_id')])->assertStatus(202);

            $this->assertSame(1, DatasetVersion::count(), "lần {$round}");
            $this->assertSame(1076, Cell::count(), "lần {$round}");
            $this->assertSame(64560, Observation::count(), "lần {$round}");
            $this->assertSame(0, (int) DB::table('observations')->selectRaw('COUNT(*) - COUNT(DISTINCT dataset_version_id, cell_id, time) d')->value('d'));
        }
        $this->assertSame(0, DatasetVersion::first()->importReport()['inserted_rows'], 'lần 2 không chèn dòng nào');

        $id = $this->postJson("/api/v1/regions/{$r->id}/networks", ['connectivity' => 4, 'h' => 2])->assertStatus(202)->json('id');
        $net = GridNetwork::find($id);
        $this->assertSame(1076, $net->node_count);
        $this->assertGreaterThan(1900, $net->edge_count);

        $t0 = microtime(true);
        // BUG-R2-26: vùng chưa công bố, quản trị đọc giá trị qua route khu làm việc
        $this->getJson("/api/v1/regions/{$r->id}/values?month=2023-07")->assertOk()->assertJsonCount(1076, 't');
        $this->assertLessThan(1.0, microtime(true) - $t0, 'giá trị một tháng ≤ 1 giây');
    }
}
