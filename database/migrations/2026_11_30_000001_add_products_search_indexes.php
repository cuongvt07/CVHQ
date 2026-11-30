<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Màn POS/Danh sách SP luôn lọc deleted_at + is_active rồi sắp theo sku: index này giúp khỏi quét + sắp xếp cả bảng.
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['deleted_at', 'is_active', 'sku'], 'products_active_sku_idx');
            $table->index('stock_quantity', 'products_stock_qty_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_active_sku_idx');
            $table->dropIndex('products_stock_qty_idx');
        });
    }
};
