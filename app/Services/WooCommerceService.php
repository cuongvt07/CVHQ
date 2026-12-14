<?php

namespace App\Services;

use App\Models\WpOrder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;

/**
 * Kết nối WooCommerce (cavathanquoc.com) — lấy đơn hàng online về lưu bảng wp_orders.
 * Cấu hình: config/services.php -> woocommerce (url/key/secret từ .env).
 */
class WooCommerceService
{
    protected string $url;
    protected string $key;
    protected string $secret;

    public function __construct()
    {
        $cfg = config('services.woocommerce');
        $this->url = rtrim($cfg['url'] ?? '', '/');
        $this->key = $cfg['key'] ?? '';
        $this->secret = $cfg['secret'] ?? '';
    }

    public function isConfigured(): bool
    {
        return $this->url !== '' && $this->key !== '' && $this->secret !== '';
    }

    /** Gọi API lấy đơn (raw). */
    public function fetchOrders(array $params = []): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        $resp = Http::withBasicAuth($this->key, $this->secret)
            ->timeout(25)
            ->get($this->url . '/wp-json/wc/v3/orders', array_merge([
                'per_page' => 30,
                'orderby' => 'date',
                'order' => 'desc',
            ], $params));

        if (!$resp->successful()) {
            return [];
        }
        return $resp->json() ?: [];
    }

    /**
     * Mốc cắt: chỉ lấy đơn tạo TỪ thời điểm này trở đi. Null = lấy tất cả.
     * Ưu tiên cấu hình DB 'mail_sync_since', fallback config services.woocommerce.sync_since.
     */
    public function syncSince(): ?Carbon
    {
        $val = \App\Models\SystemSetting::get('mail_sync_since') ?: config('services.woocommerce.sync_since');
        if (!$val) {
            return null;
        }
        try {
            return Carbon::parse($val);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Đồng bộ đơn gần đây về DB. Trả ['new' => số đơn mới, 'total' => số đơn xử lý].
     */
    public function sync(int $perPage = 30): array
    {
        $params = ['per_page' => $perPage];
        if ($since = $this->syncSince()) {
            // WooCommerce lọc theo ngày tạo (GMT).
            $params['after'] = $since->copy()->utc()->toIso8601String();
        }

        $orders = $this->fetchOrders($params);
        $new = 0;
        foreach ($orders as $o) {
            if ($this->upsertFromPayload($o)) {
                $new++;
            }
        }
        return ['new' => $new, 'total' => count($orders)];
    }

    /** Lưu/cập nhật 1 đơn từ payload WooCommerce (dùng cho cả sync lẫn webhook). Trả true nếu là đơn MỚI. */
    public function upsertFromPayload(array $o): bool
    {
        if (empty($o['id'])) {
            return false;
        }
        // Bỏ qua đơn tạo TRƯỚC mốc cắt (kể cả đến từ webhook).
        if (($since = $this->syncSince()) && !empty($o['date_created'])) {
            try {
                if (Carbon::parse($o['date_created'])->lt($since)) {
                    return false;
                }
            } catch (\Throwable $e) {
            }
        }
        $exists = WpOrder::where('wp_id', $o['id'])->exists();

        $billing = $o['billing'] ?? [];
        $name = trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? ''));
        $address = trim(implode(', ', array_filter([
            $billing['address_1'] ?? null,
            $billing['city'] ?? null,
        ])));

        $items = array_map(fn ($li) => [
            'name' => $li['name'] ?? '',
            'sku' => $li['sku'] ?? '',
            'product_id' => $li['product_id'] ?? null,
            'qty' => (int) ($li['quantity'] ?? 0),
            'total' => (int) round((float) ($li['total'] ?? 0)),
            'price' => (int) round((float) ($li['price'] ?? 0)),
            'image' => $li['image']['src'] ?? null,
        ], $o['line_items'] ?? []);

        WpOrder::updateOrCreate(
            ['wp_id' => $o['id']],
            [
                'number' => $o['number'] ?? (string) $o['id'],
                'status' => $o['status'] ?? null,
                'customer_name' => $name ?: 'Khách WP',
                'customer_phone' => $billing['phone'] ?? null,
                'customer_email' => $billing['email'] ?? null,
                'address' => $address ?: null,
                'payment_method' => $o['payment_method'] ?? null,
                'payment_title' => $o['payment_method_title'] ?? null,
                'total' => (int) round((float) ($o['total'] ?? 0)),
                'shipping_total' => (int) round((float) ($o['shipping_total'] ?? 0)),
                'discount_total' => (int) round((float) ($o['discount_total'] ?? 0)),
                'items' => $items,
                'customer_note' => $o['customer_note'] ?? null,
                'wp_created_at' => isset($o['date_created']) ? Carbon::parse($o['date_created']) : null,
                'synced_at' => now(),
            ]
            + ($exists ? [] : ['seen' => false])
        );

        return !$exists;
    }

    /**
     * Đồng bộ TRẠNG THÁI tồn (còn/hết hàng) từ admin -> WooCommerce theo SKU trùng.
     * Chỉ xét SKU CÓ bên admin. Admin là nguồn: stock_quantity > 0 = còn hàng, ngược lại = hết hàng.
     * Trả ['ok', 'matched', 'changed', 'rows' => [{sku,name,admin_stock,wp_from,wp_to,changed}], 'error'].
     */
    public function syncStockStatusFromAdmin(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'WooCommerce chưa cấu hình', 'rows' => []];
        }

        // Chống 2 người bấm đồng bộ cùng lúc (ghi chồng nhau) + không bị PHP cắt ngang giữa chừng vì quá thời gian.
        if (!\Illuminate\Support\Facades\Cache::add('wp_stock_sync_running', 1, 300)) {
            return ['ok' => false, 'error' => 'Đang có người đồng bộ khác, đợi vài phút rồi thử lại', 'rows' => []];
        }
        @set_time_limit(300);

        try {
            $result = $this->runStockSync();
        } catch (\Throwable $e) {
            // Mất mạng/timeout... -> trả lỗi rõ ràng thay vì văng 500 (đồng bộ là idempotent, chạy lại được).
            $result = ['ok' => false, 'error' => 'Lỗi kết nối WooCommerce: ' . $e->getMessage(), 'rows' => []];
        } finally {
            \Illuminate\Support\Facades\Cache::forget('wp_stock_sync_running');
        }

        // Lỗi -> ghi lại để hiện trong chuông thông báo (nhắc đồng bộ lại); thành công -> xóa cảnh báo cũ.
        try {
            if ($result['ok'] ?? false) {
                \App\Models\SystemSetting::where('key', 'wp_sync_alert')->delete();
            } else {
                \App\Models\SystemSetting::set('wp_sync_alert', [
                    'message' => (string) ($result['error'] ?? 'Lỗi không rõ'),
                    'at'      => now()->timestamp,
                ], 'Cảnh báo đồng bộ tồn WP gần nhất (hiện ở chuông thông báo)');
            }
        } catch (\Throwable $e) {
            // không để lỗi ghi cảnh báo làm hỏng kết quả đồng bộ
        }

        return $result;
    }

    protected function runStockSync(): array
    {
        // 1) Lấy toàn bộ SP trên WC (id, sku, stock_status) -> map theo SKU (chuẩn hoá hoa/thường).
        $wpBySku = [];
        for ($page = 1; $page <= 100; $page++) {
            $resp = Http::withBasicAuth($this->key, $this->secret)->timeout(40)
                ->get($this->url . '/wp-json/wc/v3/products', [
                    'per_page' => 100,
                    'page'     => $page,
                    '_fields'  => 'id,sku,stock_status',
                    '_ts'      => uniqid(), // phá cache đọc của WC -> lấy trạng thái mới nhất
                ]);
            if (!$resp->successful()) {
                // Lấy thiếu danh sách (kể cả lỗi ở trang sau) -> DỪNG, chưa cập nhật gì (tránh đồng bộ dở dang).
                return ['ok' => false, 'error' => 'Lỗi lấy sản phẩm WC trang ' . $page . ' (HTTP ' . $resp->status() . ') — chưa cập nhật gì', 'rows' => []];
            }
            $batch = $resp->json() ?: [];
            if (empty($batch)) break;
            foreach ($batch as $p) {
                $sku = strtoupper(trim((string) ($p['sku'] ?? '')));
                if ($sku === '' || empty($p['id'])) continue;
                $wpBySku[$sku] = ['id' => (int) $p['id'], 'status' => $p['stock_status'] ?? null];
            }
            if (count($batch) < 100) break;
        }

        // 2) Gộp tồn theo "mã gốc": 1 sản phẩm có 2 mã SG/HN (ZTS-52 và TS-52) coi là MỘT.
        //    Chi nhánh nào còn hàng thì vẫn là còn hàng -> tồn nhóm = tổng tồn các mã cùng mã gốc.
        $groups = []; // key => ['stock' => int, 'skus' => [sku => stock]]
        \App\Models\Product::query()
            ->whereNotNull('sku')->where('sku', '!=', '')
            ->select(['id', 'sku', 'base_name', 'name', 'stock_quantity'])
            ->chunk(500, function ($chunk) use (&$groups) {
                foreach ($chunk as $prod) {
                    $key = self::baseSku($prod->sku);
                    $qty = max(0, (int) $prod->stock_quantity);
                    $groups[$key]['name'] = $groups[$key]['name'] ?? ($prod->base_name ?: $prod->name);
                    $groups[$key]['stock'] = ($groups[$key]['stock'] ?? 0) + $qty;
                    $groups[$key]['skus'][strtoupper(trim((string) $prod->sku))] = $qty;
                }
            });

        // 3a) Mỗi SP trên WC (theo SKU của WC, có thể là mã HN hoặc mã Z) -> trạng thái theo tồn của CẢ NHÓM.
        $updates = [];
        $rows = [];
        foreach ($wpBySku as $wpSku => $wp) {
            $key = self::baseSku($wpSku);
            if (!isset($groups[$key])) continue; // chỉ SKU có cả 2 bên
            $g = $groups[$key];
            $desired = $g['stock'] > 0 ? 'instock' : 'outofstock';
            $current = $wp['status'];
            $changed = $current !== $desired;
            if ($changed) {
                $updates[] = ['id' => $wp['id'], 'stock_status' => $desired];
            }
            $parts = [];
            foreach ($g['skus'] as $sk => $q) {
                $parts[] = $sk . ': ' . $q;
            }
            $rows[] = [
                'sku'         => $wpSku,
                'name'        => $g['name'],
                'admin_stock' => $g['stock'],
                'admin_detail'=> implode(' + ', $parts),
                'wp_from'     => $current,
                'wp_to'       => $desired,
                'changed'     => $changed,
                'wp_id'       => $wp['id'],
            ];
        }

        // 3) Cập nhật hàng loạt lên WC (chunk 100 theo /products/batch). Ghi nhận SP nào THỰC SỰ cập nhật thành công.
        $failed = [];
        foreach (array_chunk($updates, 100) as $chunk) {
            $resp = Http::withBasicAuth($this->key, $this->secret)->timeout(60)
                ->post($this->url . '/wp-json/wc/v3/products/batch', ['update' => $chunk]);
            if (!$resp->successful()) {
                foreach ($chunk as $u) {
                    $failed[$u['id']] = true;
                }
                continue;
            }
            // WC trả 200 nhưng từng SP có thể lỗi riêng (có khóa "error").
            foreach ((array) $resp->json('update') as $item) {
                if (!empty($item['error']) && !empty($item['id'])) {
                    $failed[(int) $item['id']] = true;
                }
            }
        }

        foreach ($rows as &$r) {
            if ($r['changed'] && isset($failed[$r['wp_id']])) {
                $r['changed'] = false;
                $r['failed'] = true;
            }
        }
        unset($r);

        $okCount = count($updates) - count($failed);
        if ($failed) {
            return ['ok' => false, 'matched' => count($rows), 'changed' => $okCount, 'rows' => $rows,
                'error' => 'Cập nhật được ' . $okCount . '/' . count($updates) . ' SP, ' . count($failed)
                    . ' SP lỗi — bấm đồng bộ lại để cập nhật nốt (chạy lại an toàn)'];
        }

        return ['ok' => true, 'matched' => count($rows), 'changed' => count($updates), 'rows' => $rows];
    }

    /** Mã gốc để gộp 2 mã SG/HN: bỏ chữ Z đầu mã SG (ZTS-52 -> TS-52), viết hoa. */
    public static function baseSku(?string $sku): string
    {
        $sku = strtoupper(trim((string) $sku));
        return (strlen($sku) > 1 && $sku[0] === 'Z') ? substr($sku, 1) : $sku;
    }

    /** Secret ký webhook (dùng để xác minh chữ ký khi WooCommerce bắn về). */
    public function webhookSecret(): string
    {
        return 'cvhq-wc-webhook-2026';
    }

    /** Tạo webhook order.created + order.updated trỏ về $deliveryUrl (bỏ qua nếu đã tồn tại cùng URL+topic). */
    public function ensureOrderWebhooks(string $deliveryUrl): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'WooCommerce chưa cấu hình'];
        }

        $existing = Http::withBasicAuth($this->key, $this->secret)->timeout(25)
            ->get($this->url . '/wp-json/wc/v3/webhooks', ['per_page' => 100])->json() ?: [];
        $have = [];
        foreach ($existing as $w) {
            $have[($w['topic'] ?? '') . '|' . ($w['delivery_url'] ?? '')] = $w['id'] ?? null;
        }

        $out = [];
        foreach (['order.created', 'order.updated'] as $topic) {
            if (isset($have[$topic . '|' . $deliveryUrl])) {
                $out[$topic] = ['existed' => $have[$topic . '|' . $deliveryUrl]];
                continue;
            }
            $resp = Http::withBasicAuth($this->key, $this->secret)->timeout(25)
                ->post($this->url . '/wp-json/wc/v3/webhooks', [
                    'name' => 'CVHQ admin — ' . $topic,
                    'topic' => $topic,
                    'delivery_url' => $deliveryUrl,
                    'secret' => $this->webhookSecret(),
                    'status' => 'active',
                ]);
            $out[$topic] = ['created' => $resp->json('id'), 'http' => $resp->status()];
        }
        return $out;
    }
}
