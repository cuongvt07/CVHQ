<?php

namespace App\Livewire\Product;

use App\Models\Product;
use App\Models\StockCheck;
use App\Models\StockCheckItem;
use App\Models\StockCheckLog;
use App\Models\User;
use Livewire\Component;
use Livewire\WithPagination;
use App\Traits\HasPermissions;
use Illuminate\Support\Str;

class StockCheckIndex extends Component
{
    use WithPagination, HasPermissions;

    public string $mode = 'list';
    public string $search = '';
    public string $dateFilter = 'month';
    public string $dateFrom = '';
    public string $dateTo = '';
    public array $statusFilter = ['draft', 'completed'];
    public string $creatorFilter = '';
    public array $selectedChecks = [];

    public ?int $stockCheckId = null;
    public string $code = '';
    public string $branch = 'hn';
    public string $status = 'draft';
    public string $note = '';
    public string $productSearch = '';
    public string $logSession = '';
    public string $lastLoggedSearch = '';
    public array $lines = [];

    protected function getModuleKey(): string
    {
        return 'products';
    }

    public function getLockedProperty(): bool
    {
        return $this->status === 'completed';
    }

    public bool $standalone = false;
    public string $creatorName = '';
    public string $createdAtLabel = '';
    public ?int $stockCardId = null; // popup thẻ kho khi click mã hàng trong phiếu

    public function openStockCard(int $productId): void
    {
        $this->stockCardId = $productId;
    }

    public function closeStockCard(): void
    {
        $this->stockCardId = null;
    }

    public function mount(): void
    {
        $this->logSession = (string) Str::uuid();
        $this->branch = auth()->user()?->work_branch ?: 'hn';
        if (!in_array($this->branch, ['hn', 'sg'], true)) {
            $this->branch = 'hn';
        }

        // Mở chi tiết phiếu trực tiếp qua URL (?open=ID) — dùng khi mở phiếu ở tab mới
        $openId = (int) request()->query('open');
        if ($openId > 0 && StockCheck::whereKey($openId)->exists()) {
            $this->standalone = true;
            $this->edit($openId);
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFilter(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedCreatorFilter(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->stockCheckId = null;
        $this->code = '';
        $this->branch = auth()->user()?->work_branch ?: 'hn';
        if (!in_array($this->branch, ['hn', 'sg'], true)) {
            $this->branch = 'hn';
        }
        $this->status = 'draft';
        $this->note = '';
        $this->productSearch = '';
        $this->lastLoggedSearch = '';
        $this->logSession = (string) Str::uuid();
        $this->lines = [];
        $this->creatorName = auth()->user()?->name ?: '';
        $this->createdAtLabel = now()->format('d/m/Y H:i');
        $this->mode = 'edit';
        // Không tạo bản ghi rỗng ngay — phiếu chỉ được lưu khi thêm hàng / lưu tạm / hoàn thành
    }

    public function edit(int $id): void
    {
        $check = StockCheck::with(['items', 'user'])->findOrFail($id);
        $this->stockCheckId = $check->id;
        $this->code = $check->code;
        $this->branch = $check->branch ?: 'hn';
        $this->status = $check->status;
        $this->note = $check->note ?: '';
        $this->productSearch = '';
        $this->lastLoggedSearch = '';
        $this->logSession = (string) Str::uuid();
        $this->creatorName = $check->user?->name ?: '—';
        $this->createdAtLabel = $check->created_at?->format('d/m/Y H:i') ?: '';

        // Vị trí lấy LIVE từ sản phẩm (để giúp người kiểm tìm hàng), không lưu snapshot.
        $productIds = $check->items->pluck('product_id')->filter()->all();
        $locations = Product::whereIn('id', $productIds)->pluck('location', 'id');
        $images = Product::whereIn('id', $productIds)->get()->mapWithKeys(fn($p) => [$p->id => !empty($p->images) ? $p->image_url : null]);

        if ($check->status === 'draft') {
            // Refresh system_quantity từ tồn kho thực tế hiện tại
            $currentStocks = Product::whereIn('id', $productIds)->pluck('stock_quantity', 'id');

            $this->lines = $check->items->map(fn($item) => [
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'unit' => $item->unit ?: 'Cái',
                'location' => $locations[$item->product_id] ?? '',
                'image' => $images[$item->product_id] ?? null,
                'system_quantity' => (int) ($currentStocks[$item->product_id] ?? $item->system_quantity),
                // Giữ null nếu trước đó chưa nhập (không tự về 0)
                'actual_quantity' => $item->actual_quantity === null ? null : (int) $item->actual_quantity,
                'difference' => (int) $item->difference,
                'difference_value' => (int) $item->difference_value,
            ])->values()->all();

            foreach (array_keys($this->lines) as $index) {
                $this->recalculateLine($index);
            }
            // Chỉ refresh tồn kho để hiển thị — KHÔNG ghi đè DB khi mới mở phiếu.
            // Phiếu sẽ được lưu lại khi người dùng thực sự chỉnh sửa.
        } else {
            // Phiếu completed: load nguyên dữ liệu gốc, không thay đổi
            $this->lines = $check->items->map(fn($item) => [
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'unit' => $item->unit ?: 'Cái',
                'location' => $locations[$item->product_id] ?? '',
                'image' => $images[$item->product_id] ?? null,
                'system_quantity' => (int) $item->system_quantity,
                'actual_quantity' => (int) $item->actual_quantity,
                'difference' => (int) $item->difference,
                'difference_value' => (int) $item->difference_value,
            ])->values()->all();
        }

        $this->mode = 'edit';
    }

    public function cancelEdit(): void
    {
        // KHÔNG tự xoá phiếu khi quay lại — tránh mất phiếu ngoài ý muốn.
        // Giữ nguyên trang danh sách hiện tại (không resetPage).
        $this->mode = 'list';
    }

    public function deleteCheck(int $id): void
    {
        if (!auth()->user()?->hasPermission('product.stock_check_delete')) {
            $this->dispatch('notify', message: 'Bạn không có quyền xóa phiếu kiểm.', type: 'error');
            return;
        }

        StockCheckLog::where('stock_check_id', $id)->delete();
        StockCheck::where('id', $id)->delete();
        $this->resetPage();
        $this->dispatch('notify', message: 'Đã xóa phiếu kiểm.', type: 'success');
    }

    public function deleteSelected(): void
    {
        if (!auth()->user()?->hasPermission('product.stock_check_delete')) {
            $this->dispatch('notify', message: 'Bạn không có quyền xóa phiếu kiểm.', type: 'error');
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $this->selectedChecks)));
        if (empty($ids)) {
            $this->dispatch('notify', message: 'Vui lòng chọn phiếu kiểm cần xoá.', type: 'warning');
            return;
        }

        StockCheckLog::whereIn('stock_check_id', $ids)->delete();
        StockCheck::whereIn('id', $ids)->delete();
        $this->selectedChecks = [];
        $this->resetPage();
        $this->dispatch('notify', message: 'Đã xoá phiếu kiểm đã chọn.', type: 'success');
    }

    public function updatedProductSearch($value): void
    {
        if ($this->locked) {
            return;
        }

        $keyword = trim((string) $value);
        if ($keyword === '' || $keyword === $this->lastLoggedSearch) {
            return;
        }

        $this->lastLoggedSearch = $keyword;
        $this->logCheckAction('search', ['keyword' => $keyword]);
    }

    public function addProduct(int $productId): void
    {
        if ($this->locked) {
            return;
        }

        if (collect($this->lines)->contains('product_id', $productId)) {
            $product = Product::find($productId);
            $this->logCheckAction('duplicate_product', [
                'product' => $product,
                'keyword' => trim($this->productSearch) ?: null,
            ]);
            $this->productSearch = '';
            return;
        }

        $product = Product::findOrFail($productId);
        $systemQty = (int) $product->stock_quantity;

        // Sản phẩm thêm sau nổi lên ĐẦU danh sách (khỏi phải cuộn xuống cuối mỗi lần thêm).
        array_unshift($this->lines, [
            'product_id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name ?: $product->base_name,
            'unit' => $product->unit ?: $product->base_unit_code ?: 'Cái',
            'location' => $product->location ?: '',
            'image' => !empty($product->images) ? $product->image_url : null,
            'system_quantity' => $systemQty,
            'actual_quantity' => $systemQty,
            'difference' => 0,
            'difference_value' => 0,
        ]);

        $this->logCheckAction('add_product', [
            'product' => $product,
            'keyword' => trim($this->productSearch) ?: null,
            'system_quantity' => $systemQty,
            'actual_quantity' => $systemQty,
            'difference' => 0,
        ]);

        $this->productSearch = '';
        $this->persist($this->status);
    }

    public function removeLine(int $index): void
    {
        if ($this->locked) {
            return;
        }

        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->persist($this->status);
    }

    public function updatedLines($value, string $key): void
    {
        if ($this->locked) {
            return;
        }

        if (!str_ends_with($key, '.actual_quantity')) {
            return;
        }

        $index = (int) str($key)->before('.')->toString();
        $this->recalculateLine($index);
        $this->logLineAction('update_actual', $index);
        $this->persist($this->status);
    }

    private function recalculateLine(int $index): void
    {
        if (!isset($this->lines[$index])) {
            return;
        }

        $raw = $this->lines[$index]['actual_quantity'] ?? null;

        // Xóa trắng ô -> để TRỐNG (null), KHÔNG tự về 0. Coi như "chưa kiểm".
        if ($raw === null || $raw === '') {
            $this->lines[$index]['actual_quantity'] = null;
            $this->lines[$index]['difference'] = 0;
            $this->lines[$index]['difference_value'] = 0;
            return;
        }

        $actual = max(0, (int) $raw);
        $system = (int) ($this->lines[$index]['system_quantity'] ?? 0);
        $difference = $actual - $system;
        $this->lines[$index]['actual_quantity'] = $actual;
        $this->lines[$index]['difference'] = $difference;
        $this->lines[$index]['difference_value'] = abs($difference) * $this->productValue((int) $this->lines[$index]['product_id']);
    }

    private function productValue(int $productId): int
    {
        $product = Product::find($productId);
        return (int) ($product?->cost_price ?: $product?->sale_price ?: 0);
    }

    public function saveDraft(): void
    {
        if ($this->locked) {
            return;
        }

        $this->persist('draft');
        $this->logCheckAction('save_draft');
        $this->dispatch('notify', message: 'Đã lưu tạm phiếu kiểm kho.', type: 'success');
    }

    public function complete(): void
    {
        if (empty($this->lines)) {
            $this->dispatch('notify', message: 'Vui lòng thêm sản phẩm cần kiểm kho.', type: 'warning');
            return;
        }

        try {
            \DB::transaction(function () {
                // Lock row ở DB — request thứ 2 bị block cho đến khi request 1 commit
                $check = StockCheck::lockForUpdate()->find($this->stockCheckId);

                // Đã cân bằng (balanced_at có giá trị) HOẶC đang completed -> KHÔNG cân bằng lại.
                // Dùng balanced_at làm dấu vĩnh viễn: dù status có bị đổi về draft cũng không trừ kho lần 2.
                if (!$check || $check->status === 'completed' || $check->balanced_at !== null) {
                    $this->status = 'completed';
                    $this->dispatch('notify', message: 'Phiếu này đã được cân bằng kho, không thể cân bằng lại.', type: 'warning');
                    return;
                }

                $check = $this->persist('completed');
                $this->logCheckAction('complete');

                $branchLabel = strtoupper($check->branch ?? 'HN');
                $balancedAt  = now();

                foreach ($check->items as $item) {
                    // Dòng chưa nhập thực tế (null) -> CHƯA kiểm -> không đụng tồn kho.
                    if ($item->actual_quantity === null) {
                        continue;
                    }

                    $product = Product::find($item->product_id);
                    if (!$product) continue;

                    // Lấy tồn THỰC TẾ hiện tại làm mốc "trước" -> thẻ kho liền mạch,
                    // mức điều chỉnh = đếm thực tế - tồn hiện tại (chính xác kể cả khi
                    // tồn thay đổi giữa lúc đếm và lúc cân bằng).
                    $before = (int) $product->stock_quantity;
                    $target = (int) $item->actual_quantity;
                    $change = $target - $before;

                    if ($change !== 0) {
                        $product->recordStockHistory(
                            'Adjustment',
                            $change,
                            $check->id,
                            $check->code,
                            "Cân bằng kho từ phiếu kiểm ({$branchLabel})",
                            $before
                        );
                    }

                    $product->stock_quantity = $target;
                    $product->save();
                }

                $check->update(['balanced_at' => $balancedAt]);
                $this->status = 'completed';
            });
        } catch (\Exception $e) {
            $this->dispatch('notify', message: 'Lỗi: ' . $e->getMessage(), type: 'error');
            return;
        }

        $this->dispatch('notify', message: 'Đã hoàn thành và cân bằng kho.', type: 'success');

        // Mở ở tab riêng: ở lại trang chi tiết (giờ chuyển sang chế độ chỉ xem)
        if ($this->standalone) {
            return;
        }

        $this->cancelEdit();
    }

    private function persist(string $status): StockCheck
    {
        // Phiếu đã cân bằng kho (balanced_at có giá trị) thì KHÓA HOÀN TOÀN:
        // không cho ghi đè totals/items, không hạ về nháp, không sửa qua autosave.
        // complete() lần đầu vẫn chạy được vì lúc đó balanced_at còn null (set sau persist).
        if ($this->stockCheckId) {
            $existing = StockCheck::find($this->stockCheckId);
            if ($existing && $existing->balanced_at !== null) {
                $this->status = 'completed';
                return $existing->fresh('items');
            }
        }

        // An toàn chống MẤT PHIẾU: không bao giờ ghi đè một phiếu đã tồn tại bằng
        // danh sách rỗng. Autosave có thể kích hoạt khi $this->lines tạm rỗng lúc
        // mở phiếu / điều hướng → trước đây xoá sạch item và làm "mất" phiếu tạm.
        if (empty($this->lines) && $this->stockCheckId) {
            $existing = StockCheck::find($this->stockCheckId);
            if ($existing) {
                $this->status = $existing->status;
                $this->code = $existing->code;
                return $existing->fresh('items');
            }
        }

        foreach (array_keys($this->lines) as $index) {
            $this->recalculateLine((int) $index);
        }

        $totals = $this->totals();

        // Toàn bộ ghi phiếu + item chạy trong 1 transaction: nếu lỗi giữa chừng sẽ
        // rollback nguyên vẹn, không để lại phiếu rỗng (nguyên nhân mất phiếu).
        $check = \DB::transaction(function () use ($status, $totals) {
            // Chỉ đặt user_id KHI TẠO MỚI — không ghi đè người tạo gốc khi cập nhật
            // (trước đây người bấm Hoàn thành bị ghi đè thành "người tạo" của phiếu).
            $check = StockCheck::find($this->stockCheckId) ?: new StockCheck();
            $isNew = !$check->exists;

            $check->fill([
                'code' => $this->code ?: $this->nextCode(),
                'branch' => $this->branch,
                'status' => $status,
                'note' => $this->note ?: null,
                'total_actual' => $totals['actual'],
                'total_difference' => $totals['difference'],
                'total_increase' => $totals['increase'],
                'total_decrease' => $totals['decrease'],
            ]);
            if ($isNew) {
                $check->user_id = auth()->id();
            }
            $check->save();

            $check->items()->delete();
            foreach ($this->lines as $line) {
                StockCheckItem::create([
                    'stock_check_id' => $check->id,
                    'product_id' => $line['product_id'],
                    'sku' => $line['sku'],
                    'product_name' => $line['name'],
                    'unit' => $line['unit'],
                    'system_quantity' => (int) $line['system_quantity'],
                    'actual_quantity' => ($line['actual_quantity'] === null || $line['actual_quantity'] === '')
                        ? null
                        : (int) $line['actual_quantity'],
                    'difference' => (int) $line['difference'],
                    'difference_value' => (int) $line['difference_value'],
                ]);
            }

            return $check;
        });

        $this->stockCheckId = $check->id;
        $this->code = $check->code;
        $this->status = $check->status;
        $this->attachSessionLogs($check);

        return $check->fresh('items');
    }

    private function attachSessionLogs(StockCheck $check): void
    {
        StockCheckLog::where('session_key', $this->logSession)
            ->whereNull('stock_check_id')
            ->update(['stock_check_id' => $check->id]);
    }

    private function logLineAction(string $action, int $index): void
    {
        if (!isset($this->lines[$index])) {
            return;
        }

        $line = $this->lines[$index];
        $this->logCheckAction($action, [
            'product_id' => $line['product_id'] ?? null,
            'sku' => $line['sku'] ?? null,
            'product_name' => $line['name'] ?? null,
            'system_quantity' => $line['system_quantity'] ?? null,
            'actual_quantity' => $line['actual_quantity'] ?? null,
            'difference' => $line['difference'] ?? null,
        ]);
    }

    private function logCheckAction(string $action, array $data = []): void
    {
        $product = $data['product'] ?? null;

        StockCheckLog::create([
            'stock_check_id' => $this->stockCheckId,
            'session_key' => $this->logSession,
            'user_id' => auth()->id(),
            'branch' => $this->branch,
            'action' => $action,
            'keyword' => $data['keyword'] ?? null,
            'product_id' => $data['product_id'] ?? $product?->id,
            'sku' => $data['sku'] ?? $product?->sku,
            'product_name' => $data['product_name'] ?? ($product ? ($product->name ?: $product->base_name) : null),
            'system_quantity' => isset($data['system_quantity']) ? (int) $data['system_quantity'] : null,
            'actual_quantity' => isset($data['actual_quantity']) ? (int) $data['actual_quantity'] : null,
            'difference' => isset($data['difference']) ? (int) $data['difference'] : null,
        ]);
    }

    public function getRecentLogsProperty()
    {
        return StockCheckLog::query()
            ->where(function ($query) {
                $query->when($this->stockCheckId, fn($q) => $q->where('stock_check_id', $this->stockCheckId))
                    ->orWhere('session_key', $this->logSession);
            })
            ->latest()
            ->limit(10)
            ->get();
    }

    private function nextCode(): string
    {
        do {
            $code = 'KK' . now()->format('ymdHis');
        } while (StockCheck::where('code', $code)->exists());

        return $code;
    }

    public function totals(): array
    {
        $actual = collect($this->lines)->sum(fn($line) => (int) ($line['actual_quantity'] ?? 0));
        $difference = collect($this->lines)->sum(fn($line) => (int) ($line['difference'] ?? 0));
        $increase = collect($this->lines)->sum(fn($line) => max(0, (int) ($line['difference'] ?? 0)));
        $decrease = collect($this->lines)->sum(fn($line) => abs(min(0, (int) ($line['difference'] ?? 0))));

        return compact('actual', 'difference', 'increase', 'decrease');
    }

    public function getProductSuggestionsProperty()
    {
        $search = trim($this->productSearch);
        if (mb_strlen($search) < 1) {
            return collect();
        }

        return Product::query()
            ->where(function ($query) use ($search) {
                $keywords = array_filter(explode(' ', $search));
                foreach ($keywords as $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $pattern = '(^|[^0-9])' . $keyword . '([^0-9]|$)';
                        // Chỉ tìm mã/tên/thùng; LIKE (rẻ) loại trước, REGEXP chỉ chạy trên dòng còn lại.
                        $like = '%' . addcslashes($keyword, '%_\\') . '%';
                        $q->where(fn($w) => $w->where('sku', 'like', $like)->whereRaw("sku REGEXP ?", [$pattern]))
                            ->orWhere(fn($w) => $w->where('name', 'like', $like)->whereRaw("name REGEXP ?", [$pattern]))
                            ->orWhere(fn($w) => $w->where('location', 'like', $like)->whereRaw("location REGEXP ?", [$pattern]));
                    });
                }
            })
            ->orderByRaw("CASE
                WHEN sku = ? THEN 1
                WHEN sku LIKE ? THEN 2
                WHEN name = ? THEN 3
                WHEN name LIKE ? THEN 4
                WHEN location = ? THEN 5
                ELSE 6
            END", [$search, $search . '%', $search, $search . '%', $search])
            ->limit(12)
            ->get();
    }

    private function checksQuery()
    {
        return StockCheck::with('user')
            ->when($this->search, fn($q) => $q->where(function ($sub) {
                $sub->where('code', 'like', "%{$this->search}%")
                    ->orWhereHas('items', function ($iq) {
                        $iq->where('sku', 'like', "%{$this->search}%")
                            ->orWhere('product_name', 'like', "%{$this->search}%");
                    });
            }))
            ->when($this->dateFilter === 'month', fn($q) => $q->where('created_at', '>=', now()->startOfMonth()))
            ->when($this->dateFilter === 'custom' && $this->dateFrom, fn($q) => $q->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateFilter === 'custom' && $this->dateTo, fn($q) => $q->whereDate('created_at', '<=', $this->dateTo))
            ->when(!empty($this->statusFilter), fn($q) => $q->whereIn('status', $this->statusFilter))
            ->when($this->creatorFilter, fn($q) => $q->where('user_id', $this->creatorFilter))
            ->latest();
    }

    public function render()
    {
        $checks = $this->checksQuery()->paginate(15);

        return view('livewire.product.stock-check-index', [
            'checks' => $checks,
            'creators' => User::query()
                ->whereIn('id', StockCheck::query()->select('user_id')->whereNotNull('user_id'))
                ->orderBy('name')
                ->get(['id', 'name']),
            'totals' => $this->totals(),
        ])->layout('layouts.app');
    }
}
