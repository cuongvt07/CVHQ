<?php

namespace App\Livewire\Wp;

use App\Models\WpOrder;
use Livewire\Component;

class WpOrderBell extends Component
{
    public int $count = 0;   // số đơn WP chưa xử lý
    public int $unseen = 0;  // số đơn mới chưa xem (chấm đỏ)

    public int $lastId = 0;      // id đơn WP lớn nhất đã biết lúc mở trang -> chỉ đơn mới hơn mới bật popup
    public array $popup = [];    // đơn mới đang hiện popup bắt nhân viên xử lý

    public function mount(): void
    {
        $this->refreshCounts();
        $this->lastId = (int) (WpOrder::max('id') ?? 0);

        // Đơn mới (trong 24h) mà chưa ai xem/xử lý thì hiện popup ngay khi mở trang, để không bị bỏ sót.
        $pending = WpOrder::open()->where('seen', false)
            ->where('wp_created_at', '>=', now()->subDay())
            ->orderBy('id')->limit(5)->get();
        if ($pending->isNotEmpty()) {
            $this->popup = $pending->map(fn($o) => $this->toPopup($o))->all();
        }
    }

    protected function toPopup(WpOrder $o): array
    {
        return [
            'id'      => $o->id,
            'number'  => $o->number,
            'name'    => $o->customer_name,
            'phone'   => $o->customer_phone,
            'address' => $o->address,
            'total'   => (int) $o->total,
            'note'    => $o->customer_note,
            'time'    => $o->wp_created_at?->format('H:i d/m'),
            'items'   => collect($o->items ?? [])->map(fn($i) => [
                'name' => $i['name'] ?? '',
                'sku'  => $i['sku'] ?? '',
                'qty'  => (int) ($i['qty'] ?? 0),
            ])->all(),
        ];
    }

    protected function refreshCounts(): void
    {
        $this->count = WpOrder::pending()->whereNull('handled_at')->count();
        $this->unseen = WpOrder::where('seen', false)->count();
    }

    /**
     * Poll định kỳ (NHẸ): chỉ ĐẾM DB, không gọi API WooCommerce ngoài mỗi 30s
     * (trước đây gọi HTTP ngoài trên MỌI trang -> khựng định kỳ). Đơn mới vẫn về
     * real-time qua webhook; kêu chuông khi số đếm tăng.
     */
    public function tick(): void
    {
        $old = $this->count;
        $this->refreshCounts();

        // Đơn mới về sau lúc mở trang -> bật popup NGAY (kèm chuông) để nhân viên gọi khách sớm.
        $new = WpOrder::open()->where('id', '>', $this->lastId)->orderBy('id')->limit(10)->get();
        if ($new->isNotEmpty()) {
            $this->lastId = (int) $new->max('id');
            $known = collect($this->popup)->pluck('id')->all();
            foreach ($new as $o) {
                if (!in_array($o->id, $known, true)) {
                    $this->popup[] = $this->toPopup($o);
                }
            }
            $this->dispatch('wp-new-order', count: $new->count());
        } elseif ($this->count > $old) {
            $this->dispatch('wp-new-order', count: $this->count - $old);
        }
    }

    /** Nhân viên đã nhận thông báo -> đóng popup, đơn không bật lại nữa (vẫn còn trong "Chưa xử lý"). */
    public function dismissPopup(): void
    {
        $ids = collect($this->popup)->pluck('id')->all();
        if ($ids) {
            WpOrder::whereIn('id', $ids)->update(['seen' => true]);
        }
        $this->popup = [];
        $this->refreshCounts();
    }

    /** Đánh dấu đã đọc (tắt chấm đỏ) khi mở tab thông báo. */
    public function markSeen(): void
    {
        WpOrder::where('seen', false)->update(['seen' => true]);
        $this->unseen = 0;
    }

    public function render()
    {
        return view('livewire.wp.wp-order-bell', [
            'recent' => WpOrder::pending()->whereNull('handled_at')
                ->orderByDesc('wp_created_at')->limit(8)->get(),
        ]);
    }
}
