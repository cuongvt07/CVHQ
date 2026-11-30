<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Đổi tên hiển thị phần mềm CVHQ POS -> KIOT CVHQ (chỉ đổi khi chưa ai tự đặt tên khác).
    public function up(): void
    {
        DB::table('system_settings')->where('key', 'app_name')->where('value', 'CVHQ POS')
            ->update(['value' => 'KIOT CVHQ', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'app_name')->where('value', 'KIOT CVHQ')
            ->update(['value' => 'CVHQ POS', 'updated_at' => now()]);
    }
};
