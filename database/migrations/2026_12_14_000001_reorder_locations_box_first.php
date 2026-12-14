<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // "Giá treo" không được làm thùng gốc: sản phẩm có cả giá treo và thùng thì đưa thùng lên đầu.
    // Có backup vị trí cũ (products_location_backup_20261214) để hoàn tác.
    private function split(?string $loc): array
    {
        $seen = [];
        foreach (preg_split('/[,;|\r\n]+/', (string) $loc) as $t) {
            $t = mb_strtoupper(trim($t));
            if ($t !== '' && !isset($seen[$t])) {
                $seen[$t] = $t;
            }
        }
        return array_values($seen);
    }

    private function isShelf(string $t): bool
    {
        return mb_stripos($t, 'treo') !== false;
    }

    public function up(): void
    {
        if (!Schema::hasTable('products_location_backup_20261214')) {
            Schema::create('products_location_backup_20261214', function (Blueprint $table) {
                $table->unsignedBigInteger('id')->primary();
                $table->text('location')->nullable();
            });
        }

        DB::table('products')->whereNotNull('location')->where('location', 'like', '%treo%')->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $p) {
                    $old = $this->split($p->location);
                    $new = array_merge(
                        array_values(array_filter($old, fn($t) => !$this->isShelf($t))),
                        array_values(array_filter($old, fn($t) => $this->isShelf($t)))
                    );
                    if ($old === $new || count($old) < 2) {
                        continue;
                    }

                    DB::table('products_location_backup_20261214')->updateOrInsert(['id' => $p->id], ['location' => $p->location]);

                    // Tồn từng thùng theo thứ tự CŨ (gốc = tồn tổng - tổng thùng phụ đã lưu).
                    $stored = DB::table('product_box_stocks')->where('product_id', $p->id)->pluck('quantity', 'box_code')
                        ->mapWithKeys(fn($q, $c) => [mb_strtoupper($c) => (int) $q])->all();
                    $hasExplicit = !empty($stored);
                    $sumOthers = 0;
                    $qty = [];
                    foreach ($old as $i => $code) {
                        if ($i === 0) continue;
                        $qty[$code] = max(0, (int) ($stored[$code] ?? 0));
                        $sumOthers += $qty[$code];
                    }
                    $qty[$old[0]] = max(0, (int) $p->stock_quantity - $sumOthers);

                    DB::table('products')->where('id', $p->id)->update(['location' => implode(', ', $new)]);

                    // Chưa từng nhập tồn từng thùng (chỉ là tự gán vào thùng đầu) -> toàn bộ tồn thuộc thùng gốc mới.
                    DB::table('product_box_stocks')->where('product_id', $p->id)->delete();
                    if ($hasExplicit) {
                        foreach (array_slice($new, 1) as $code) {
                            DB::table('product_box_stocks')->insert([
                                'product_id' => $p->id, 'box_code' => $code, 'quantity' => $qty[$code] ?? 0,
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('products_location_backup_20261214')) {
            foreach (DB::table('products_location_backup_20261214')->get() as $b) {
                DB::table('products')->where('id', $b->id)->update(['location' => $b->location]);
            }
        }
    }
};
