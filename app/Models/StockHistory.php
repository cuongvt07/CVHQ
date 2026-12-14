<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockHistory extends Model
{
    protected $fillable = [
        'product_id',
        'type',
        'reference_id',
        'reference_code',
        'quantity_before',
        'quantity_change',
        'quantity_after',
        'note',
        'user_id'
    ];

    /**
     * Link tới chứng từ gốc của dòng thẻ kho: hóa đơn / phiếu kiểm kho / phiếu gửi hàng (null nếu không có).
     * Phân biệt theo mã chứng từ: KK... = phiếu kiểm, CK-... = phiếu gửi hàng, còn lại = hóa đơn.
     */
    public function getReferenceUrlAttribute(): ?string
    {
        $id = $this->reference_id;
        $code = (string) $this->reference_code;
        if (!$id || $code === '') {
            return null;
        }
        if (strncmp($code, 'KK', 2) === 0) {
            return route('products.stock-checks', ['open' => $id]);
        }
        if (strncmp($code, 'CK-', 3) === 0 || $this->type === 'Transfer') {
            return route('products.transfers', ['open' => $id]);
        }
        if (in_array($this->type, ['Sale', 'Cancel', 'Return'], true)
            || ($this->type === 'Adjustment' && strncmp($code, 'HD', 2) === 0)) {
            return route('invoices.detail', $id);
        }
        return null;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        // Lấy cả nhân viên đã xóa mềm để thẻ kho vẫn hiển thị đúng tên người thao tác.
        return $this->belongsTo(User::class)->withTrashed();
    }
}
