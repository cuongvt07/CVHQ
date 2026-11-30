<?php

namespace App\Livewire\Product;

use App\Models\Product;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use App\Imports\ProductsImport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Traits\WithBulkActions;
use App\Traits\HasPermissions;
use App\Traits\WithColumnVisibility;
use App\Traits\WithUserPreferences;
use App\Traits\WithChunkedImport;
use App\Support\ProductRowImporter;
use App\Exports\ProductsTemplateExport;

class ProductIndex extends Component
{
    use WithPagination, WithFileUploads, WithBulkActions, HasPermissions, WithColumnVisibility, WithUserPreferences, WithChunkedImport;

    protected function getModuleKey(): string
    {
        return 'products';
    }

    protected function getPersistedProperties(): array
    {
        return ['perPage', 'branch'];
    }

    protected function getDefaultVisibleColumns(): array
    {
        return ['sku', 'brand', 'category', 'location', 'stock', 'price', 'actions'];
    }

    public $search = '';
    public $category = 'All';
    public $selectedCategories = [];
    public $boxCode = '';
    public $brandFilter = '';
    public $stockStatus = 'all';
    public $perPage = 10;
    public $branch = 'all';
    public $quickEditMode = false;

    // Sửa nhanh tồn kho -> bắt buộc nhập lý do (lưu vào thẻ kho).
    public $showStockReason = false;
    public $stockEditId = null;
    public $stockEditProductName = '';
    public $stockEditSku = '';
    public $stockEditOld = 0;
    public $stockEditNew = 0;
    public $stockEditReason = '';

    // Form sửa SP: GIẢM tồn kho -> bắt buộc nhập lý do (tăng thì áp dụng ngay).
    public $editStockOriginal = 0;
    public $editStockReason = '';

    // Đồng bộ trạng thái SP (còn/hết hàng) admin -> WooCommerce
    public bool $wpSyncing = false;
    public array $wpSyncRows = [];
    public array $wpSyncSummary = [];
    public $sortField = 'created_at';
    public $sortDirection = 'desc';

    // Bulk Add Feature
    public $bulkPrefix = '';
    public $bulkBaseName = '';
    public $bulkSalePrice = 0;
    public $bulkCommission = 0;
    public $bulkRowCount = 30;
    public array $bulkProducts = [];
    public array $bulkRowImages = []; // ảnh riêng từng dòng (key = index dòng)
    // public $commissionRanges = [];

    protected $queryString = [
        'perPage' => ['except' => 10],
        'branch' => ['except' => 'all'],
        'sortField' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
        'visibleColumns' => ['except' => ['sku', 'name', 'brand', 'category', 'price', 'stock', 'location', 'actions']],
    ];

    public function mount()
    {
        // Điều hướng từ nhật ký/thông báo: /products?open=ID -> lọc danh sách tới đúng sản phẩm.
        $openId = request()->query('open');
        if ($openId) {
            $product = \App\Models\Product::withTrashed()->find($openId);
            if ($product) {
                $this->search = $product->sku ?: ($product->base_name ?: $product->name);
            }
        }
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingCategory()
    {
        $this->resetPage();
        if ($this->category !== 'All') {
            $this->selectedCategories = [$this->category];
        } else {
            $this->selectedCategories = [];
        }
    }

    public function updatedSelectedCategories()
    {
        $this->resetPage();
    }

    public function updatedBoxCode()
    {
        $this->resetPage();
    }

    public function updatedStockStatus()
    {
        $this->resetPage();
    }

    public function updatedBranch()
    {
        $this->resetPage();
    }

    public function updatingPerPage()
    {
        $this->resetPage();
    }

    public function updatedSortField()
    {
        if (!array_key_exists($this->sortField, $this->sortableFields())) {
            $this->sortField = 'created_at';
        }

        $this->resetPage();
    }

    public function updatedSortDirection()
    {
        if (!in_array($this->sortDirection, ['asc', 'desc'], true)) {
            $this->sortDirection = 'desc';
        }

        $this->resetPage();
    }

    public function updatedSalePrice()
    {
        // Hoa hồng tự động theo dải giá CHỈ áp dụng cho loại "tiền".
        if ($this->commission_type === 'percent' || !$this->isAutoCommissionEnabled()) {
            return;
        }

        $this->commission_amount = $this->commissionForPrice((int) $this->sale_price);
    }

    protected function isAutoCommissionEnabled(): bool
    {
        return filter_var(\App\Models\SystemSetting::get('auto_commission_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Loại hoa hồng mặc định chung (amount|percent) cho sản phẩm tạo mới. */
    protected function defaultCommissionType(): string
    {
        $type = \App\Models\SystemSetting::get('commission_default_type', 'amount');
        return in_array($type, ['amount', 'percent'], true) ? $type : 'amount';
    }

    /** % hoa hồng mặc định chung khi loại mặc định là percent. */
    protected function defaultCommissionPercent(): float
    {
        return (float) \App\Models\SystemSetting::get('commission_default_percent', 0);
    }

    /**
     * Danh sách vị trí hàng hóa đã tồn tại — dùng để gợi ý khi nhập vị trí
     * (cả thêm từng sản phẩm lẫn thêm hàng loạt).
     */
    public function getLocationOptionsProperty(): array
    {
        return \App\Models\Product::boxCatalog();
    }

    /** Đồng bộ trạng thái còn/hết hàng từ admin -> WooCommerce (SKU trùng), rồi mở popup liệt kê. */
    public function syncWpStatus(): void
    {
        $this->wpSyncing = true;
        $result = app(\App\Services\WooCommerceService::class)->syncStockStatusFromAdmin();
        $this->wpSyncing = false;

        if (!($result['ok'] ?? false)) {
            $this->dispatch('notify', message: 'Lỗi đồng bộ: ' . ($result['error'] ?? 'không rõ'), type: 'error');
            return;
        }

        $this->wpSyncRows = $result['rows'] ?? [];
        $this->wpSyncSummary = [
            'matched' => (int) ($result['matched'] ?? 0),
            'changed' => (int) ($result['changed'] ?? 0),
        ];
        $this->dispatch('open-wp-sync');
        $this->dispatch('notify',
            message: 'Đồng bộ xong: cập nhật ' . $this->wpSyncSummary['changed'] . '/' . $this->wpSyncSummary['matched'] . ' SP trùng SKU.',
            type: 'success');
    }

    protected function commissionForPrice(int $price): int
    {
        $ranges = \App\Models\SystemSetting::get('commission_ranges', []);
        if (!is_array($ranges)) {
            return 0;
        }

        foreach ($ranges as $range) {
            $min = (int) ($range['min'] ?? 0);
            $max = (int) ($range['max'] ?? 0);
            $amount = (int) ($range['amount'] ?? 0);

            // Mốc trên (max) tính BAO GỒM: nhập đúng số cuối mốc (190, 290…) vẫn khớp.
            if ($price >= $min && ($max <= 0 || $price <= $max)) {
                return $amount;
            }
        }

        return 0;
    }

    public function clearFilter($type, $value = null)
    {
        if ($type === 'all') {
            $this->selectedCategories = [];
            $this->boxCode = '';
            $this->brandFilter = '';
            $this->stockStatus = 'all';
            $this->search = '';
            $this->category = 'All';
            $this->branch = 'all';
        } elseif ($type === 'selectedCategories') {
            if ($value) {
                $this->selectedCategories = array_diff($this->selectedCategories, [$value]);
            } else {
                $this->selectedCategories = [];
            }
        } elseif ($type === 'boxCode') {
            $this->boxCode = '';
        } elseif ($type === 'brandFilter') {
            $this->brandFilter = '';
        } elseif ($type === 'stockStatus') {
            $this->stockStatus = 'all';
        } elseif ($type === 'search') {
            $this->search = '';
        }

        $this->resetPage();
    }

    public function clearSelection(): void
    {
        // Ngắt khỏi danh sách đã lưu trước khi bỏ chọn -> danh sách không bị xóa trắng nhầm.
        $this->activeListId = null;
        $this->showSelectedOnly = false;
        $this->selectedRows = [];
        $this->selectAll = false;
    }

    public $expandedProductId = null;
    public int $historyPage = 1;
    public int $historyPerPage = 20;

    public function toggleHistory($id)
    {
        $this->historyPage = 1;
        if ($this->expandedProductId === $id) {
            $this->expandedProductId = null;
        } else {
            $this->expandedProductId = $id;
        }
    }

    public function historyGoto($page): void
    {
        $this->historyPage = max(1, (int) $page);
    }

    /**
     * Thẻ kho đầy đủ từ lúc bắt đầu, phân trang thủ công (mới nhất trước).
     * Lấy dư 1 dòng của trang kế để đối chiếu "tồn đầu" với "tồn cuối" dòng cũ hơn
     * -> đánh dấu chỗ chuỗi tồn kho bị đứt (nơi phát sinh lệch).
     */
    protected function getHistoryData(?int $productId): ?array
    {
        if (!$productId) {
            return null;
        }

        $per = $this->historyPerPage;
        $base = \App\Models\StockHistory::where('product_id', $productId);
        $total = (clone $base)->count();
        $last = max(1, (int) ceil($total / $per));
        $page = min(max(1, $this->historyPage), $last);

        $rows = (clone $base)->with('user')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->skip(($page - 1) * $per)->take($per + 1)->get();
        $older = $rows->count() > $per ? $rows->pop() : null;

        foreach ($rows->values() as $i => $h) {
            $next = $rows[$i + 1] ?? $older;
            $h->chain_break = $next && (int) $next->quantity_after !== (int) $h->quantity_before;
            $h->calc_break = (int) $h->quantity_before + (int) $h->quantity_change !== (int) $h->quantity_after;
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last' => $last];
    }

    // ===== Danh sách sản phẩm đã chọn (lưu lại, chọn dần nhiều ngày rồi in) =====
    public ?int $activeListId = null;
    public string $newListName = '';
    public bool $showSelectedOnly = false;

    protected function myList(?int $id): ?\App\Models\ProductSelectionList
    {
        return $id ? \App\Models\ProductSelectionList::where('user_id', auth()->id())->find($id) : null;
    }

    // Đang mở danh sách -> mỗi lần tick/bỏ tick tự lưu luôn, không sợ quên.
    protected function syncActiveList(): void
    {
        $list = $this->myList($this->activeListId);
        if (!$list) {
            $this->activeListId = null;
            return;
        }
        $list->update(['product_ids' => array_values(array_unique(array_map('intval', $this->selectedRows)))]);
    }

    public function updatedSelectedRows()
    {
        $this->selectAll = false;
        $this->syncActiveList();
        if ($this->showSelectedOnly) {
            $this->resetPage();
        }
    }

    // Tick "chọn tất cả" chỉ tác động trang hiện tại, KHÔNG xóa phần đã chọn ở trang/ngày khác.
    public function updatedSelectAll($value)
    {
        $pageIds = $this->getRecordsForBulk()->pluck('id')->map(fn($id) => (string) $id)->toArray();
        $this->selectedRows = $value
            ? array_values(array_unique(array_merge($this->selectedRows, $pageIds)))
            : array_values(array_diff($this->selectedRows, $pageIds));
        $this->syncActiveList();
    }

    public function updatedShowSelectedOnly()
    {
        $this->resetPage();
    }

    public function saveSelectionList(): void
    {
        if (empty($this->selectedRows)) {
            $this->dispatch('notify', message: 'Hãy tick chọn sản phẩm trước khi lưu danh sách.', type: 'error');
            return;
        }
        $name = trim($this->newListName) ?: 'Danh sách ' . now()->format('d/m/Y H:i');
        $list = \App\Models\ProductSelectionList::create([
            'user_id' => auth()->id(),
            'name' => mb_substr($name, 0, 150),
            'product_ids' => array_values(array_unique(array_map('intval', $this->selectedRows))),
        ]);
        $this->activeListId = $list->id;
        $this->newListName = '';
        $this->dispatch('notify', message: 'Đã lưu danh sách. Từ giờ tick thêm/bỏ tick sẽ tự lưu.', type: 'success');
    }

    public function openSelectionList($id): void
    {
        $list = $this->myList((int) $id);
        if (!$list) {
            return;
        }
        $this->activeListId = $list->id;
        $this->selectedRows = array_map('strval', $list->ids());
        $this->selectAll = false;
        $this->resetPage();
    }

    // Đóng danh sách (danh sách vẫn được giữ nguyên trong kho đã lưu).
    public function closeSelectionList(): void
    {
        $this->activeListId = null;
        $this->selectedRows = [];
        $this->selectAll = false;
        $this->showSelectedOnly = false;
        $this->resetPage();
    }

    public function deleteSelectionList($id): void
    {
        $list = $this->myList((int) $id);
        if (!$list) {
            return;
        }
        $list->delete();
        if ($this->activeListId === (int) $id) {
            $this->closeSelectionList();
        }
    }

    // Form properties
    public $productId;
    // Tồn theo thùng PHỤ khi sửa SP: ['D02' => 20, ...]. Thùng gốc = tồn tổng - tổng thùng phụ.
    public array $boxQty = [];
    public $sku, $base_name, $category_path, $brand, $sale_price, $cost_price, $commission_amount, $stock_quantity, $location;
    public $commission_type = 'amount';   // 'amount' (tiền) | 'percent' (%)
    public $commission_percent = 0;       // dùng khi commission_type = 'percent'
    public $is_active = true;
    public $newImages = []; // Array of UploadedFile objects
    public $existingImages = []; // Array of strings (paths)
    public $capturedImages = []; // Array of Base64 strings
    public $productAttributes = []; // [['key' => '', 'value' => '']]
    public $existingKeys = [];
    public $isAutoGenerated = false;

    protected $rules = [
        'sku' => 'required|unique:products,sku',
        'base_name' => 'required|min:3',
        'category_path' => 'nullable',
        'brand' => 'nullable',
        'sale_price' => 'required|numeric|min:0',
        'cost_price' => 'nullable|numeric|min:0',
        'commission_type' => 'nullable|in:amount,percent',
        'commission_percent' => 'nullable|numeric|min:0|max:100',
        'stock_quantity' => 'nullable|numeric|min:0',
        'location' => 'nullable|string|max:255',
        'is_active' => 'boolean',
        'newImages.*' => 'nullable|image|max:5120',
    ];

    /* ===== Import Excel đồng bộ theo chunk (WithChunkedImport) ===== */

    protected function importChunkSize(): int
    {
        // Mỗi dòng có thể tải ảnh từ URL nên để chunk nhỏ cho request ngắn.
        return 20;
    }

    protected function importFinishedId(): string
    {
        return 'products';
    }

    /** Đọc file Excel sản phẩm thành mảng (dùng heading-row snake_case). */
    protected function readImportRows(string $absolutePath): array
    {
        $reader = new class implements \Maatwebsite\Excel\Concerns\ToArray, \Maatwebsite\Excel\Concerns\WithHeadingRow {
            public function array(array $array)
            {
                return $array;
            }
        };
        $data = Excel::toArray($reader, $absolutePath);
        return $data[0] ?? [];
    }

    /** Upsert 1 sản phẩm từ 1 dòng dữ liệu. */
    protected function importOneRow(array $row, int $rowNumber): void
    {
        ProductRowImporter::import($row);
    }

    protected function finalizeImport(): void
    {
        \Cache::forget('product_filter_lists');
    }

    /** Tải file Excel mẫu cho import sản phẩm. */
    public function downloadTemplate()
    {
        return Excel::download(new ProductsTemplateExport, 'mau-nhap-san-pham.xlsx');
    }

    public function resetForm()
    {
        $this->productId = null;
        $this->sku = '';
        $this->base_name = '';
        $this->category_path = '';
        $this->brand = '';
        $this->sale_price = 0;
        $this->cost_price = 0;
        $this->commission_amount = 0;
        $this->commission_type = $this->defaultCommissionType();
        $this->commission_percent = $this->defaultCommissionPercent();
        $this->stock_quantity = 1;
        $this->location = '';
        $this->boxQty = [];
        $this->is_active = true;
        $this->newImages = [];
        $this->existingImages = [];
        $this->capturedImages = [];
        $this->productAttributes = [];
        $this->isAutoGenerated = false;
        $this->editStockOriginal = 0;
        $this->editStockReason = '';
        $this->resetErrorBag();
    }

    public function addAttribute()
    {
        $this->productAttributes[] = ['key' => '', 'value' => ''];
    }

    public function removeAttribute($index)
    {
        unset($this->productAttributes[$index]);
        $this->productAttributes = array_values($this->productAttributes);
    }

    public function loadAttributeSuggestions()
    {
        $this->existingKeys = Product::getUniqueAttributeKeys();
    }

    public function create()
    {
        $this->resetForm();
        $this->loadAttributeSuggestions();

        // SKU starts blank — user types a prefix (e.g. "GTS") and tabs to auto-fill.
        if ($this->isAutoCommissionEnabled()) {
            $this->updatedSalePrice();
        }

        $this->dispatch('open-product-modal');
    }

    /**
     * Livewire hook: on SKU changes, auto-complete to next available SKU using prefix.
     * Format: <prefix>-<number>. Prefix is CASE-SENSITIVE: "abc", "ABC", "Abc" are distinct.
     */
    public function updatedSku($value): void
    {
        if ($this->productId) return; // edit mode — never rewrite

        $value = trim((string) $value);
        if ($value === '') {
            $this->sku = '';
            $this->isAutoGenerated = false;
            return;
        }

        if ($this->sku !== $value) {
            $this->sku = $value;
        }

        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $value)) {
            $this->isAutoGenerated = false;
            return;
        }

        // Already in full format <prefix>-<number> → user typed a specific SKU, don't rewrite
        if (preg_match('/-\d+$/', $value)) {
            $this->isAutoGenerated = false;
            return;
        }

        // Strip trailing dash if user typed "abc-" — treat as just "abc"
        $prefix = rtrim($value, '-');

        // Require prefix to be at least 2 characters to avoid aggressive auto-completion on single-letter entry
        if (strlen($prefix) < 2) {
            $this->isAutoGenerated = false;
            return;
        }

        $nextSku = $this->nextSkuForPrefix($prefix);
        if ($nextSku !== $value) {
            $this->sku = $nextSku;
            $this->isAutoGenerated = true;
        } else {
            $this->isAutoGenerated = false;
        }
    }

    /**
     * Wire:click handler for the "Tạo mã" button — explicit re-suggest.
     */
    public function suggestSku(): void
    {
        if ($this->productId) return;
        $value = trim((string) $this->sku);
        if ($value === '') {
            $this->sku = $this->generateNewSku();
            $this->isAutoGenerated = true;
            return;
        }
        // Strip trailing "-N" (full SKU like "abc-123") or trailing dash to recover the prefix
        $prefix = preg_replace('/-?\d+$/', '', $value);
        $prefix = rtrim($prefix, '-');
        if ($prefix === '') $prefix = $value;
        $this->sku = $this->nextSkuForPrefix($prefix);
        $this->isAutoGenerated = true;
    }

    /**
     * Alias used by the product modal's "Tạo mã tự động" button (wire:click="generateSku").
     */
    public function generateSku(): void
    {
        $this->suggestSku();
    }

    /**
     * Auto-generate SKU for a brand-new product.
     * Pattern: "SP" + zero-padded 6-digit sequence (e.g. SP000001).
     * Picks the highest existing SP-numeric SKU and adds 1; falls back to SP000001.
     */
    private function generateNewSku(): string
    {
        $prefix = \App\Models\SystemSetting::get('sku_prefix', 'SP');
        $padding = (int) \App\Models\SystemSetting::get('sku_padding', 6);
        return $this->nextSkuForPrefix($prefix, $padding);
    }

    /**
     * Compute the next non-conflicting SKU for a given non-digit prefix.
     * FORMAT: <PREFIX>-<NUMBER>. Match only SKUs with dash separator.
     * "ABC" matches "ABC-1", "ABC-099" — NOT "ABC1", "ABCD-1", "ABC-X1".
     */
    private function nextSkuForPrefix(string $prefix, ?int $padding = null): string
    {
        $prefix = strtoupper(trim($prefix));
        $prefix = rtrim($prefix, '-'); // strip trailing dash if user typed it
        if ($prefix === '') return '';

        $defaultPadding = (int) \App\Models\SystemSetting::get('sku_padding', 6);
        $padding = $padding ?? $defaultPadding;

        // EXACT match via SQL REGEXP: ^<prefix>-<digits>$
        $pattern = '^' . preg_quote($prefix, '/') . '-[0-9]+$';

        $existing = Product::whereRaw('sku REGEXP ?', [$pattern])
            ->pluck('sku');

        $maxNumber = 0;
        $maxPadding = 0;
        $rx = '/^' . preg_quote($prefix, '/') . '-(\d+)$/i';
        $hasExisting = false;

        foreach ($existing as $sku) {
            if (preg_match($rx, $sku, $m)) {
                $hasExisting = true;
                $num = (int) $m[1];
                if ($num > $maxNumber) {
                    $maxNumber = $num;
                    $maxPadding = strlen($m[1]);
                }
            }
        }

        // If no existing SKU for this prefix, start at 1 with no padding (clean "ABC-1")
        // unless this is the default system-generated SKU (use configured padding for "SP-000001")
        if (!$hasExisting) {
            $maxPadding = ($padding > 0 && $prefix === strtoupper((string) \App\Models\SystemSetting::get('sku_prefix', 'SP')))
                ? $padding
                : 1;
        }

        $nextNumber = $maxNumber + 1;
        $candidate = $prefix . '-' . str_pad((string) $nextNumber, $maxPadding, '0', STR_PAD_LEFT);
        while (Product::where('sku', $candidate)->exists()) {
            $nextNumber++;
            $candidate = $prefix . '-' . str_pad((string) $nextNumber, $maxPadding, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }

    public function edit($id)
    {
        $this->resetForm();
        $this->loadAttributeSuggestions();
        $product = Product::findOrFail($id);
        $this->productId = $product->id;
        $this->sku = $product->sku;
        $this->base_name = $product->base_name;
        $this->category_path = $product->category_path;
        $this->brand = $product->brand;
        $this->sale_price = $product->sale_price;
        $this->cost_price = $product->cost_price;
        $this->commission_amount = $product->commission_amount;
        $this->commission_type = $product->commission_type ?: 'amount';
        $this->commission_percent = $product->commission_percent;
        $this->stock_quantity = $product->stock_quantity;
        $this->editStockOriginal = (int) $product->stock_quantity;
        $this->editStockReason = '';
        $this->location = $product->location;
        $this->boxQty = [];
        foreach ($product->boxBreakdown() as $b) {
            if (!$b['root']) {
                $this->boxQty[$b['code']] = $b['qty'];
            }
        }
        $this->is_active = $product->is_active;
        $this->existingImages = is_array($product->images) ? $product->images : [];
        $this->newImages = [];
        $this->capturedImages = [];

        $this->productAttributes = [];
        if (!empty($product->attributes) && is_array($product->attributes)) {
            foreach ($product->attributes as $key => $value) {
                $this->productAttributes[] = ['key' => $key, 'value' => $value];
            }
        }

        $this->dispatch('open-product-modal');
    }

    public function save($keepOpen = false)
    {
        $this->location = \App\Models\Product::normalizeLocation($this->location);

        $currentSku = $this->sku;
        $rules = $this->rules;
        if ($this->productId) {
            $rules['sku'] = 'required|unique:products,sku,' . $this->productId;
        }

        $this->validate($rules);

        // Tồn các thùng phụ không được vượt tồn tổng (thùng gốc = phần còn lại).
        $__codes = \App\Models\Product::splitLocation($this->location);
        $__sumOthers = 0;
        foreach (array_slice($__codes, 1) as $__c) {
            $__sumOthers += max(0, (int) ($this->boxQty[$__c] ?? 0));
        }
        $__total = (int) ($this->stock_quantity === '' || $this->stock_quantity === null ? 1 : $this->stock_quantity);
        if ($__sumOthers > $__total) {
            $this->addError('location', "Tồn các thùng phụ ({$__sumOthers}) vượt tổng tồn kho ({$__total}). Giảm số ở thùng phụ hoặc tăng tổng tồn.");
            return;
        }

        // Sửa tồn kho trong form: GIẢM tồn -> bắt buộc nhập lý do (tăng thì áp dụng ngay).
        if ($this->productId) {
            $existing = Product::find($this->productId);
            if ($existing) {
                $oldStock = (int) $existing->stock_quantity;
                $newStock = (int) ($this->stock_quantity === '' || $this->stock_quantity === null ? 1 : $this->stock_quantity);
                if ($newStock < $oldStock && trim((string) $this->editStockReason) === '') {
                    $this->addError('editStockReason', 'Giảm tồn kho cần nhập lý do.');
                    return;
                }
            }
        }

        // Parse structured attributes
        $attributes = [];
        foreach ($this->productAttributes as $attr) {
            $key = trim($attr['key'] ?? '');
            if (!empty($key)) {
                $attributes[$key] = trim($attr['value'] ?? '');
            }
        }

        $productData = [
            'sku' => $this->sku,
            'base_name' => $this->base_name,
            'category_path' => $this->category_path,
            'brand' => $this->brand,
            'sale_price' => $this->sale_price,
            'cost_price' => $this->cost_price === '' || $this->cost_price === null ? 0 : $this->cost_price,
            'stock_quantity' => $this->stock_quantity === '' || $this->stock_quantity === null ? 1 : $this->stock_quantity,
            'location' => $this->location,
            'is_active' => $this->is_active,
            'attributes' => $attributes,
        ];

        // Hoa hồng: nhân viên có quyền edit_commission có thể sửa luôn; nhân viên không có quyền chỉ được nhập khi TẠO MỚI.
        $canEditCommission = auth()->user()?->hasPermission('product.edit_commission');
        $this->commission_type = in_array($this->commission_type, ['amount', 'percent'], true) ? $this->commission_type : 'amount';
        // Hoa hồng tự động theo dải giá chỉ áp dụng cho loại "tiền".
        if ($this->commission_type === 'amount' && $this->isAutoCommissionEnabled()) {
            $this->commission_amount = $this->commissionForPrice((int) $this->sale_price);
        }
        if ($canEditCommission || !$this->productId || $this->isAutoCommissionEnabled()) {
            $productData['commission_type'] = $this->commission_type;
            if ($this->commission_type === 'percent') {
                $productData['commission_percent'] = (float) ($this->commission_percent ?: 0);
                // Quy đổi ra tiền để các nơi đọc commission_amount trực tiếp vẫn đúng.
                $productData['commission_amount'] = (int) round(((float) $this->sale_price) * ((float) $this->commission_percent) / 100);
            } else {
                $productData['commission_amount'] = (int) ($this->commission_amount ?: 0);
                $productData['commission_percent'] = 0;
            }
        }

        // Process Images
        $allImagePaths = $this->existingImages;

        // Handle uploaded images
        foreach ($this->newImages as $image) {
            $allImagePaths[] = $image->store('products', 'public');
        }

        // Handle captured images (Base64)
        foreach ($this->capturedImages as $base64) {
            $imageData = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $base64));
            $fileName = 'products/' . Str::random(40) . '.png';
            \Storage::disk('public')->put($fileName, $imageData);
            $allImagePaths[] = $fileName;
        }

        $productData['images'] = $allImagePaths;

        if ($this->productId) {
            $product = Product::findOrFail($this->productId);
            $oldStock = (int) $product->stock_quantity;
            $product->update($productData);
            // Sửa số lượng trực tiếp trên form -> ghi thẻ kho phần chênh lệch
            $newStock = (int) $product->stock_quantity;
            if ($newStock !== $oldStock) {
                $note = $newStock < $oldStock
                    ? 'Sửa SP (giảm tồn): ' . trim((string) $this->editStockReason)
                    : 'Điều chỉnh khi sửa sản phẩm (tăng tồn)';
                $product->recordStockHistory(
                    'Adjustment', $newStock - $oldStock,
                    null, null, $note, $oldStock
                );
            }
            $this->dispatch('notify', message: 'Cập nhật sản phẩm thành công!', type: 'success');
        } else {
            $product = Product::create($productData);
            // Khởi tạo tồn kho khi thêm sản phẩm mới -> ghi thẻ kho
            $initStock = (int) $product->stock_quantity;
            if ($initStock !== 0) {
                $product->recordStockHistory(
                    'Initial', $initStock,
                    null, null, 'Khởi tạo tồn kho khi thêm sản phẩm', 0
                );
            }
            $this->dispatch('notify', message: 'Thêm sản phẩm thành công!', type: 'success');
        }

        $this->syncBoxStocks($product);

        if ($keepOpen) {
            $nextSku = $this->getNextSku($currentSku);

            // Clone data logic: keep everything except specific fields
            $this->productId = null;
            $this->sku = $nextSku;
            $this->location = '';
            $this->boxQty = [];
            $this->productAttributes = [];

            $this->loadAttributeSuggestions();
            $this->dispatch('notify', message: 'Đã lưu và sao chép dữ liệu cho sản phẩm tiếp theo!', type: 'success');
        } else {
            $this->dispatch('close-product-modal');
            $this->resetForm();
        }
    }

    // Lưu tồn các thùng PHỤ theo form; thùng không còn trong vị trí thì xóa (tồn của nó tự về thùng gốc).
    protected function syncBoxStocks(Product $product): void
    {
        $codes = \App\Models\Product::splitLocation($product->location);
        $secondary = array_slice($codes, 1);

        \App\Models\ProductBoxStock::where('product_id', $product->id)
            ->whereNotIn('box_code', $secondary ?: [''])->delete();

        $existing = \App\Models\ProductBoxStock::where('product_id', $product->id)->pluck('quantity', 'box_code');
        foreach ($secondary as $code) {
            $qty = array_key_exists($code, $this->boxQty) ? max(0, (int) $this->boxQty[$code]) : (int) ($existing[$code] ?? 0);
            \App\Models\ProductBoxStock::updateOrCreate(
                ['product_id' => $product->id, 'box_code' => $code],
                ['quantity' => $qty]
            );
        }
    }

    public function saveAndCreateNext()
    {
        $this->save(true);
    }

    // Bulk Add Methods
    public function openBulkAddModal()
    {
        $this->bulkPrefix = \App\Models\SystemSetting::get('sku_prefix', 'SP');
        $this->bulkBaseName = '';
        $this->bulkSalePrice = 0;
        $this->bulkCommission = 0;
        $this->bulkRowCount = 30;
        $this->bulkRowImages = [];
        $this->bulkProducts = [];
        $this->addBulkRow($this->bulkRowCount);

        $this->dispatch('open-bulk-modal');
    }

    /**
     * Mã SKU đầu tiên sẽ được gán cho lô hàng loạt (xem trước theo tiền tố hiện tại).
     */
    public function getNextBulkSkuProperty(): string
    {
        return $this->nextSkuForPrefix((string) $this->bulkPrefix);
    }

    /**
     * Mã SP xem trước cho từng dòng: chỉ dòng đã nhập (màu/phân loại hoặc vị trí)
     * mới được cấp mã, tự nhảy tiến theo thứ tự.
     */
    public function getBulkSkusProperty(): array
    {
        $first = $this->nextBulkSku;
        if (preg_match('/^(.*?)(\d+)$/', $first, $m)) {
            $base = $m[1];
            $num = (int) $m[2];
            $pad = strlen($m[2]);
        } else {
            $base = $first . '-';
            $num = 1;
            $pad = 3;
        }

        $skus = [];
        $k = 0;
        foreach ($this->bulkProducts as $i => $row) {
            $filled = trim((string) ($row['attribute'] ?? '')) !== '' || trim((string) ($row['location'] ?? '')) !== '';
            $skus[$i] = $filled ? ($base . str_pad((string) ($num + $k), $pad, '0', STR_PAD_LEFT)) : '';
            if ($filled) {
                $k++;
            }
        }
        return $skus;
    }

    /** Số sản phẩm sẽ được tạo (dòng có màu/phân loại hoặc vị trí). */
    public function getBulkFilledCountProperty(): int
    {
        $c = 0;
        foreach ($this->bulkProducts as $row) {
            if (trim((string) ($row['attribute'] ?? '')) !== '' || trim((string) ($row['location'] ?? '')) !== '') {
                $c++;
            }
        }
        return $c;
    }

    public function removeBulkRowImage($index)
    {
        unset($this->bulkRowImages[$index]);
    }

    public function updatedBulkSalePrice()
    {
        if (!$this->isAutoCommissionEnabled()) {
            return;
        }

        $this->bulkCommission = $this->commissionForPrice((int) $this->bulkSalePrice);
    }

    // Tự nhảy hoa hồng theo GIÁ RIÊNG của từng dòng khi nhập (nếu bật auto hoa hồng).
    public function updatedBulkProducts($value, $key): void
    {
        if (!$this->isAutoCommissionEnabled()) {
            return;
        }
        if (!str_ends_with((string) $key, '.price')) {
            return;
        }

        $index = (int) explode('.', $key)[0];
        $price = (int) ($this->bulkProducts[$index]['price'] ?? 0);
        // Có giá riêng -> hoa hồng theo giá riêng; bỏ trống -> để theo hoa hồng chung.
        $this->bulkProducts[$index]['commission'] = $price > 0
            ? $this->commissionForPrice($price)
            : '';
    }

    public function applyBulkRowCount()
    {
        $target = max(1, min(200, (int) $this->bulkRowCount));
        $this->bulkRowCount = $target;
        $current = count($this->bulkProducts);

        if ($target > $current) {
            $this->addBulkRow($target - $current);
            return;
        }

        if ($target < $current) {
            $this->bulkProducts = array_slice($this->bulkProducts, 0, $target);
            $this->bulkRowImages = array_filter($this->bulkRowImages, fn ($k) => $k < $target, ARRAY_FILTER_USE_KEY);
        }
    }

    public function addBulkRow($count = 1)
    {
        for ($i = 0; $i < $count; $i++) {
            $this->bulkProducts[] = [
                'attribute' => '',
                'location' => '',
                'price' => '',        // để trống = dùng giá chung
                'commission' => '',   // để trống = dùng hoa hồng chung
                'stock' => 1
            ];
        }
    }

    public function removeBulkRow($index)
    {
        unset($this->bulkProducts[$index]);
        $this->bulkProducts = array_values($this->bulkProducts);

        // Dồn lại ảnh riêng cho khớp index mới.
        $imgs = [];
        foreach ($this->bulkRowImages as $k => $v) {
            if ($k == $index) {
                continue;
            }
            $imgs[$k > $index ? $k - 1 : $k] = $v;
        }
        $this->bulkRowImages = $imgs;
    }

    public function saveBulkProducts()
    {
        $this->validate([
            'bulkPrefix' => 'required|min:1',
            'bulkBaseName' => 'required|min:2',
            'bulkSalePrice' => 'required|numeric|min:0',
            'bulkRowImages.*' => 'nullable|image|max:5120',
        ]);

        if (empty($this->bulkProducts)) {
            $this->dispatch('notify', message: 'Vui lòng thêm ít nhất 1 dòng sản phẩm!', type: 'warning');
            return;
        }

        $count = 0;
        $canEditCommission = auth()->user()?->hasPermission('product.edit_commission');
        if ($this->isAutoCommissionEnabled()) {
            $this->bulkCommission = $this->commissionForPrice((int) $this->bulkSalePrice);
        }

        foreach ($this->bulkProducts as $index => $row) {
            $attrVal = trim($row['attribute'] ?? '');
            $location = \App\Models\Product::normalizeLocation($row['location'] ?? '');
            if ($attrVal === '' && $location === '') {
                continue;
            }

            // Generate SKU
            $sku = $this->nextSkuForPrefix($this->bulkPrefix);

            // Build attributes array
            $attributes = [];
            if ($attrVal !== '') {
                $attributes['Màu sắc/Phân loại'] = $attrVal;
            }

            // Giá riêng từng dòng (để trống = dùng giá chung)
            $rowPrice = ($row['price'] ?? '') !== '' && $row['price'] !== null
                ? (int) $row['price']
                : (int) $this->bulkSalePrice;

            // Hoa hồng: auto theo giá dòng nếu bật; nếu không thì lấy riêng/chung.
            if ($this->isAutoCommissionEnabled()) {
                $rowCommission = $this->commissionForPrice($rowPrice);
            } elseif ($canEditCommission) {
                $rowCommission = ($row['commission'] ?? '') !== '' && $row['commission'] !== null
                    ? (int) $row['commission']
                    : (int) $this->bulkCommission;
            } else {
                $rowCommission = 0;
            }

            // Ảnh riêng từng dòng (nếu có).
            $rowImages = [];
            $img = $this->bulkRowImages[$index] ?? null;
            if ($img && method_exists($img, 'store')) {
                $rowImages[] = $img->store('products', 'public');
            }

            $productData = [
                'sku' => $sku,
                'base_name' => $this->bulkBaseName,
                'category_path' => '',
                'brand' => '',
                'sale_price' => $rowPrice,
                'commission_amount' => $rowCommission,
                'stock_quantity' => $row['stock'] === '' || $row['stock'] === null ? 1 : (int)$row['stock'],
                'location' => $location,
                'is_active' => true,
                'attributes' => $attributes,
                'images' => $rowImages,
            ];

            $newProduct = Product::create($productData);
            // Khởi tạo tồn kho khi thêm hàng loạt -> ghi thẻ kho
            $initStock = (int) $newProduct->stock_quantity;
            if ($initStock !== 0) {
                $newProduct->recordStockHistory(
                    'Initial', $initStock,
                    null, null, 'Khởi tạo tồn kho (thêm hàng loạt)', 0
                );
            }
            $count++;
        }

        if ($count === 0) {
            $this->dispatch('notify', message: 'Chưa có dòng nào có màu hoặc vị trí để lưu.', type: 'warning');
            return;
        }

        $this->bulkRowImages = [];
        $this->dispatch('notify', message: "Đã thêm thành công {$count} sản phẩm!", type: 'success');
        $this->dispatch('close-bulk-modal');
    }


    // Nhân bản SP sang mã Sài Gòn (Z + mã gốc, tồn 0, giữ nguyên các trường khác kể cả ảnh).
    protected function copyProductsToSG(array $ids): array
    {
        $count = 0;
        $skipped = 0;

        foreach (Product::whereIn('id', $ids)->get() as $product) {
            $newSku = 'Z' . $product->sku;

            if (Str::startsWith($product->sku, 'Z') || Product::where('sku', $newSku)->exists()) {
                $skipped++;
                continue;
            }

            $newProduct = $product->replicate();
            $newProduct->sku = $newSku;
            $newProduct->stock_quantity = 0;
            $newProduct->reserved_quantity = 0;
            $newProduct->save();

            $count++;
        }

        return [$count, $skipped];
    }

    protected function notifyCopyToSG(int $count, int $skipped): void
    {
        $message = "Đã tạo mã Sài Gòn cho {$count} sản phẩm.";
        if ($skipped > 0) {
            $message .= " (Bỏ qua {$skipped} mã đã tồn tại hoặc không hợp lệ)";
        }
        $this->dispatch('notify', message: $message, type: $count > 0 ? 'success' : 'warning');
    }

    public function bulkCopyToSG()
    {
        if (empty($this->selectedRows)) {
            $this->dispatch('notify', message: 'Vui lòng chọn sản phẩm cần sao chép!', type: 'warning');
            return;
        }

        [$count, $skipped] = $this->copyProductsToSG($this->selectedRows);

        $this->activeListId = null;
        $this->showSelectedOnly = false;
        $this->selectedRows = [];
        $this->selectAll = false;

        $this->notifyCopyToSG($count, $skipped);
        $this->branch = 'sg'; // Switch to SG branch to see new items
    }

    // Nút nhanh trên từng dòng: tạo mã Sài Gòn cho đúng 1 sản phẩm, giữ nguyên bộ lọc/lựa chọn hiện tại.
    public function copyOneToSG($id)
    {
        [$count, $skipped] = $this->copyProductsToSG([(int) $id]);
        $this->notifyCopyToSG($count, $skipped);
    }

    public function removeImage($index, $type)
    {
        if ($type === 'existing') {
            unset($this->existingImages[$index]);
            $this->existingImages = array_values($this->existingImages);
        } elseif ($type === 'new') {
            unset($this->newImages[$index]);
            $this->newImages = array_values($this->newImages);
        } elseif ($type === 'captured') {
            unset($this->capturedImages[$index]);
            $this->capturedImages = array_values($this->capturedImages);
        }
    }

    public function addCapturedImage($dataUri)
    {
        $this->capturedImages[] = $dataUri;
    }

    private function getNextSku($sku)
    {
        if (empty($sku))
            return '';

        $nextSku = $sku;
        $iteration = 0;

        while ($iteration < 100) { // Safety break
            // Try to match pattern TEXT-NUMBER or just TEXTNUMBER
            if (preg_match('/^(.*?)(\d+)$/', $nextSku, $matches)) {
                $prefix = $matches[1];
                $number = (int) $matches[2];
                $nextNumber = $number + 1;

                // Keep leading zeros if any
                $nextNumberStr = str_pad((string) $nextNumber, strlen($matches[2]), '0', STR_PAD_LEFT);
                $nextSku = $prefix . $nextNumberStr;
            } else {
                // If no trailing number, just add -1
                $nextSku = $nextSku . '-1';
            }

            // Check if this SKU exists
            if (!Product::where('sku', $nextSku)->exists()) {
                return $nextSku;
            }

            $iteration++;
        }

        return $nextSku . '-copy';
    }

    public function confirmDelete($id)
    {
        if (!auth()->user()?->hasPermission('product.delete')) {
            $this->dispatch('notify', message: 'Bạn không có quyền xóa sản phẩm.', type: 'error');
            return;
        }

        $this->productId = $id;
        $this->dispatch('open-delete-modal');
    }

    public function delete()
    {
        if (!auth()->user()?->hasPermission('product.delete')) {
            $this->dispatch('notify', message: 'Bạn không có quyền xóa sản phẩm.', type: 'error');
            return;
        }

        $product = Product::find($this->productId);
        if ($product) {
            foreach ((array) $product->images as $path) {
                if ($path) Storage::disk('public')->delete($path);
            }
            $product->delete();
        }
        $this->dispatch('notify', message: 'Đã xóa sản phẩm!', type: 'success');
        $this->dispatch('close-delete-modal');
        $this->productId = null;
    }

    public function bulkDelete()
    {
        if (!auth()->user()?->hasPermission('product.delete')) {
            $this->dispatch('notify', message: 'Bạn không có quyền xóa sản phẩm.', type: 'error');
            return;
        }

        if (empty($this->selectedRows)) return;

        $products = $this->getModelForBulk()::whereIn('id', $this->selectedRows)->get(['id', 'images']);
        foreach ($products as $product) {
            foreach ((array) $product->images as $path) {
                if ($path) Storage::disk('public')->delete($path);
            }
        }
        $products->each->delete();

        $this->activeListId = null;
        $this->showSelectedOnly = false;
        $this->selectedRows = [];
        $this->selectAll = false;

        $this->dispatch('notify', message: 'Đã xóa các mục đã chọn!', type: 'success');
    }

    public function toggleStatus($id)
    {
        $product = Product::findOrFail($id);
        $product->update(['is_active' => !$product->is_active]);
        $this->dispatch('notify', message: 'Cập nhật trạng thái thành công!', type: 'success');
    }

    public function updateField($id, $field, $value)
    {
        $product = Product::findOrFail($id);

        $rules = [
            'sku' => 'required|unique:products,sku,' . $id,
            'base_name' => 'required|min:3',
            'brand' => 'nullable|string|max:255',
            'category_path' => 'nullable|string|max:255',
            'sale_price' => 'required|numeric|min:0',
            'location' => 'nullable|string|max:255',
            'stock_quantity' => 'nullable|numeric|min:0',
        ];

        if (!isset($rules[$field]))
            return;

        try {
            $validator = \Validator::make([$field => $value], [$field => $rules[$field]]);
            if ($validator->fails()) {
                throw new \Exception($validator->errors()->first());
            }

            if ($field === 'stock_quantity') {
                $change = (int) $value - (int) $product->stock_quantity;
                if ($change !== 0) {
                    $product->recordStockHistory(
                        'Adjustment',
                        $change,
                        null,
                        null,
                        'Điều chỉnh thủ công (Sửa nhanh)'
                    );
                }
            }

            $updates = [$field => $value];
            if ($field === 'sale_price' && $this->isAutoCommissionEnabled()) {
                $updates['commission_amount'] = $this->commissionForPrice((int) $value);
            }

            $product->update($updates);
            $this->dispatch('notify', message: 'Cập nhật thành công!', type: 'success');
        } catch (\Exception $e) {
            $this->dispatch('notify', message: 'Lỗi: ' . $e->getMessage(), type: 'error');
            // Force refresh to revert invalid UI state
            $this->dispatch('$refresh');
        }
    }

    /** Mở hộp nhập lý do khi sửa nhanh tồn kho (nếu số lượng thay đổi). */
    public function requestStockEdit($id, $value): void
    {
        $product = Product::find($id);
        if (!$product) {
            return;
        }
        $new = (int) $value;
        $old = (int) $product->stock_quantity;
        if ($new === $old) {
            return; // không đổi -> bỏ qua
        }
        // Tăng tồn -> KHÔNG cần lý do, áp dụng ngay (vẫn ghi thẻ kho).
        if ($new > $old) {
            $change = $new - $old;
            $product->recordStockHistory('Adjustment', $change, null, null, 'Sửa nhanh: tăng tồn', $old);
            $product->update(['stock_quantity' => $new]);
            $this->dispatch('notify', message: 'Đã tăng tồn kho.', type: 'success');
            return;
        }
        // Giảm tồn -> BẮT BUỘC nhập lý do (dò lại sau khi có vấn đề).
        $this->stockEditId = $id;
        $this->stockEditProductName = $product->name;
        $this->stockEditSku = $product->sku;
        $this->stockEditOld = $old;
        $this->stockEditNew = $new;
        $this->stockEditReason = '';
        $this->resetErrorBag('stockEditReason');
        $this->showStockReason = true;
    }

    public function confirmStockEdit(): void
    {
        $reason = trim((string) $this->stockEditReason);
        if ($reason === '') {
            $this->addError('stockEditReason', 'Vui lòng nhập lý do điều chỉnh.');
            return;
        }

        $product = Product::find($this->stockEditId);
        if ($product) {
            $old = (int) $product->stock_quantity;
            $new = (int) $this->stockEditNew;
            $change = $new - $old;
            if ($change !== 0) {
                // Ghi thẻ kho kèm lý do (dò lại sau này).
                $product->recordStockHistory('Adjustment', $change, null, null, 'Sửa nhanh: ' . $reason, $old);
                $product->update(['stock_quantity' => $new]);
            }
        }

        $this->showStockReason = false;
        $this->stockEditId = null;
        $this->dispatch('notify', message: 'Đã cập nhật tồn kho (đã lưu lý do vào thẻ kho).', type: 'success');
    }

    public function cancelStockEdit(): void
    {
        $this->showStockReason = false;
        $this->stockEditId = null;
        // Làm mới để ô tồn kho hiển thị lại giá trị cũ.
        $this->dispatch('$refresh');
    }

    public function sortBy($field)
    {
        if (!array_key_exists($field, $this->sortableFields())) {
            return;
        }

        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    protected function sortableFields(): array
    {
        return [
            'created_at' => 'created_at',
            'sku' => 'sku',
            'base_name' => 'base_name',
            'name' => 'name',
            'brand' => 'brand',
            'category_path' => 'category_path',
            'location' => 'location',
            'stock_quantity' => 'stock_quantity',
            'sale_price' => 'sale_price',
        ];
    }

    protected function currentSortField(): string
    {
        return $this->sortableFields()[$this->sortField] ?? 'created_at';
    }

    protected function currentSortDirection(): string
    {
        return in_array($this->sortDirection, ['asc', 'desc'], true) ? $this->sortDirection : 'desc';
    }

    protected function hasManualSort(): bool
    {
        return $this->currentSortField() !== 'created_at' || $this->currentSortDirection() !== 'desc';
    }

    protected function applySort($query): void
    {
        $query->orderBy($this->currentSortField(), $this->currentSortDirection())
            ->orderBy('id', 'desc');
    }

    public function getProducts()
    {
        $query = $this->filteredQuery();

        $this->applySort($query);

        return $query->paginate($this->perPage)->onEachSide(1);
    }

    // Truy vấn sau khi áp tìm kiếm + bộ lọc (chưa sắp xếp/phân trang) — dùng chung cho danh sách và gợi ý thùng.
    protected function filteredQuery()
    {
        $hasManualSort = $this->hasManualSort();

        $query = Product::query()
            ->when($this->branch !== 'all', function ($query) {
                if ($this->branch === 'sg') {
                    $query->where('sku', 'LIKE', 'Z%');
                } else {
                    $query->where('sku', 'NOT LIKE', 'Z%');
                }
            })
            ->when($this->search, function ($query) use ($hasManualSort) {
                $keywords = array_filter(explode(' ', $this->search));
                foreach ($keywords as $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        // LIKE trước (rẻ) để loại nhanh dòng không chứa từ khóa, rồi mới REGEXP kiểm ranh giới số.
                        $re = '(^|[^0-9])' . $keyword . '([^0-9]|$)';
                        $like = '%' . addcslashes($keyword, '%_\\') . '%';
                        $q->where(fn($w) => $w->where('sku', 'like', $like)->whereRaw('sku REGEXP ?', [$re]))
                            ->orWhere(fn($w) => $w->where('name', 'like', $like)->whereRaw('name REGEXP ?', [$re]));
                    });
                }

                if (!$hasManualSort) {
                    $query->orderByRaw("CASE
                        WHEN sku = ? THEN 1
                        WHEN sku LIKE ? THEN 2
                        WHEN name LIKE ? THEN 3
                        ELSE 4
                    END", [$this->search, $this->search . '%', $this->search . '%']);
                }
            })
            ->when($this->showSelectedOnly, function ($query) {
                $query->whereIn('id', $this->selectedRows ?: [0]);
            })
            ->when($this->selectedCategories, function ($query) {
                $query->whereIn('category_path', $this->selectedCategories);
            })
            ->when($this->boxCode, function ($query) {
                $query->whereRaw("location REGEXP ?", ['(^|[^0-9])' . $this->boxCode . '([^0-9]|$)']);
            })
            ->when($this->brandFilter, function ($query) {
                $query->where('brand', $this->brandFilter);
            })
            ->when($this->stockStatus !== 'all', function ($query) {
                if ($this->stockStatus === 'in_stock')
                    $query->where('stock_quantity', '>', 0);
                if ($this->stockStatus === 'out_of_stock')
                    $query->where('stock_quantity', '<=', 0);
                if ($this->stockStatus === 'low_stock')
                    $query->where('stock_quantity', '<', 10)->where('stock_quantity', '>', 0);
            });

        return $query;
    }

    // ===== Thùng: gợi ý theo kết quả tìm kiếm + quản lý ghi chú thùng =====
    public bool $showBoxManager = false;
    public string $boxManagerSearch = '';
    public string $newBoxCode = '';

    public function filterByBox($code): void
    {
        $this->boxCode = (string) $code;
        $this->showBoxManager = false;
        $this->resetPage();
    }

    public function openBoxManager(): void
    {
        $this->showBoxManager = true;
        $this->boxManagerSearch = '';
    }

    public function closeBoxManager(): void
    {
        $this->showBoxManager = false;
    }

    public function saveBoxNote($code, $note): void
    {
        $code = mb_strtoupper(trim((string) $code));
        if ($code === '') {
            return;
        }
        $note = trim((string) $note);
        $row = \App\Models\BoxNote::where('code', $code)->first();
        if ($note === '') {
            $row?->delete();
        } elseif ($row) {
            $row->update(['note' => $note]);
        } else {
            \App\Models\BoxNote::create(['code' => $code, 'note' => $note]);
        }
    }

    public function addBox(): void
    {
        $code = mb_strtoupper(trim($this->newBoxCode));
        if ($code === '') {
            return;
        }
        \App\Models\BoxNote::firstOrCreate(['code' => $code], ['note' => '']);
        $this->newBoxCode = '';
        $this->boxManagerSearch = $code;
    }

    protected function getRecordsForBulk()
    {
        return $this->getProducts();
    }

    protected function getModelForBulk()
    {
        return Product::class;
    }

    public function render()
    {
        // 3 danh sách filter ít đổi -> cache để không quét bảng mỗi nhịp poll/keystroke.
        // Cache bị xóa khi sản phẩm được lưu/xóa (xem Product::booted).
        $filters = \Cache::remember('product_filter_lists', 600, function () {
            return [
                'categories' => Product::whereNotNull('category_path')->distinct()->pluck('category_path'),
                'brands' => Product::whereNotNull('brand')->distinct()->pluck('brand'),
                'box_codes' => Product::whereNotNull('location')->distinct()->pluck('location'),
            ];
        });

        $products = $this->getProducts();
        // Gợi ý thùng chứa nhiều mã của kết quả đang tìm (chỉ khi đang tìm và chưa lọc theo thùng).
        $boxSuggestions = (trim((string) $this->search) !== '' && trim((string) $this->boxCode) === '')
            ? \App\Models\Product::boxSuggestions($this->filteredQuery())
            : [];
        $boxCatalog = $this->showBoxManager ? \App\Models\Product::boxCatalog() : [];
        // Mã Z đã tồn tại của các SP trong trang -> ẩn nút "Tạo mã Sài Gòn" ở những SP đã có bản Z.
        $existingZSkus = Product::whereIn('sku', $products->pluck('sku')->map(fn ($s) => 'Z' . $s)->all())
            ->pluck('sku')->flip()->all();

        return view('livewire.product.product-index', [
            'products' => $products,
            'boxSuggestions' => $boxSuggestions,
            'boxCatalog' => $boxCatalog,
            'existingZSkus' => $existingZSkus,
            'historyData' => $this->getHistoryData($this->expandedProductId ? (int) $this->expandedProductId : null),
            'savedLists' => \App\Models\ProductSelectionList::where('user_id', auth()->id())->orderByDesc('updated_at')->get(),
            'categories_list' => $filters['categories'],
            'brands_list' => $filters['brands'],
            'box_codes_list' => $filters['box_codes'],
        ])->layout('layouts.app');
    }
}
