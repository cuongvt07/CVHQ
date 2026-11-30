<?php

use App\Livewire\Customer\CustomerIndex;
use App\Livewire\Dashboard\DashboardIndex;
use App\Livewire\HeroSection;
use App\Livewire\Invoice\InvoiceIndex;
use App\Livewire\Pos\PosTerminal;
use App\Livewire\Product\ProductIndex;
use App\Livewire\Auth\Login;
use Illuminate\Support\Facades\Route;

// Webhook WooCommerce (đơn hàng bắn về) — public, miễn CSRF.
Route::post('/wp-webhook', [\App\Http\Controllers\WpWebhookController::class, 'handle'])->name('wp.webhook');

// Debug IP — mở tại cửa hàng để xem server nhận được địa chỉ nào (dùng cấu hình khóa check-in).
Route::get('/debug/ip', function () {
    return response()->json([
        'clientIp_dung_de_khoa' => \App\Models\SystemSetting::clientIp(),
        'request_ip'            => request()->ip(),
        'request_ips_chain'     => request()->ips(),
        'X-Forwarded-For'       => request()->header('X-Forwarded-For'),
        'X-Real-IP'             => request()->header('X-Real-IP'),
        'CF-Connecting-IP'      => request()->header('CF-Connecting-IP'),
        'REMOTE_ADDR'           => request()->server('REMOTE_ADDR'),
    ], 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
})->name('debug.ip');

// Auth Routes
Route::get('/login', Login::class)->name('login')->middleware('guest');
Route::post('/logout', function() {
    Auth::logout();
    session()->invalidate();
    session()->regenerateToken();
    return redirect()->route('login');
})->name('logout');

// Admin Dashboard & Protected Modules
Route::middleware(['auth'])->group(function () {
    Route::get('/', DashboardIndex::class)->name('dashboard');
    Route::get('/pos', PosTerminal::class)->name('pos');
    Route::get('/products', ProductIndex::class)->name('products');
    Route::get('/products/restock', \App\Livewire\Product\RestockPlan::class)->name('products.restock');
    Route::get('/products/restock/print', function () {
        abort_unless(auth()->user()->hasPermission('restock'), 403, 'Bạn không có quyền xem Dự toán nhập hàng!');
        $ids = array_filter(explode(',', (string) request()->query('ids', '')));
        $products = \App\Models\Product::whereIn('id', $ids)
            ->orderBy('stock_quantity', 'asc')
            ->get();
        return view('pos.print-restock', ['products' => $products]);
    })->name('products.restock.print');
    Route::get('/products/selection/{list}/print', function (int $list) {
        $list = \App\Models\ProductSelectionList::where('user_id', auth()->id())->findOrFail($list);
        $products = \App\Models\Product::whereIn('id', $list->ids())->orderBy('sku')->get();
        return view('pos.print-product-selection', ['list' => $list, 'products' => $products]);
    })->name('products.selection.print');
    Route::get('/products/stock-checks',\App\Livewire\Product\StockCheckIndex::class)->name('products.stock-checks');
    Route::get('/products/transfers', \App\Livewire\Product\StockTransferIndex::class)->name('products.transfers');
    Route::get('/products/transfers/print/{transfer}', function (App\Models\StockTransfer $transfer) {
        return view('pos.print-transfer', ['transfer' => $transfer]);
    })->name('products.transfer.print');
    Route::get('/categories', \App\Livewire\Category\CategoryIndex::class)->name('categories');
    Route::get('/customers', CustomerIndex::class)->name('customers');
    Route::get('/users', \App\Livewire\User\UserIndex::class)->name('users');
    Route::get('/commissions', \App\Livewire\Product\ProductCommission::class)->name('commissions');
    Route::get('/commissions/settings', \App\Livewire\System\CommissionSettings::class)->name('commissions.settings');
    Route::get('/reports/commissions', \App\Livewire\Report\CommissionReport::class)->name('reports.commissions');
    Route::get('/reports/overview', \App\Livewire\Report\OverviewReport::class)->name('reports.overview');
    Route::get('/reports/sales', \App\Livewire\Report\SalesReport::class)->name('reports.sales');
    Route::get('/reports/sales/day/{date}', \App\Livewire\Report\SalesDayDetail::class)->name('reports.sales.day');
    Route::get('/invoices', InvoiceIndex::class)->name('invoices');
    Route::get('/wp-orders', \App\Livewire\Wp\WpOrderIndex::class)->name('wp.orders');
    Route::get('/invoices/returns', \App\Livewire\Invoice\ReturnIndex::class)->name('invoices.returns');
    Route::get('/invoices/{invoice}', \App\Livewire\Invoice\InvoiceDetail::class)->name('invoices.detail');
    Route::get('/system/logs', \App\Livewire\System\ActivityLogList::class)->name('system.logs');
    Route::get('/system/settings', \App\Livewire\System\SystemSettings::class)->name('system.settings');
    Route::get('/system/shifts', \App\Livewire\System\WorkShiftSettings::class)->name('system.shifts');
    Route::get('/reports/payroll', \App\Livewire\Report\PayrollReport::class)->name('reports.payroll');
    Route::get('/branches', \App\Livewire\System\BranchIndex::class)->name('branches');

    Route::get('/pos/print/{invoice}', function (App\Models\Invoice $invoice) {
        if (!auth()->user()->hasPermission('pos') && !auth()->user()->hasPermission('invoices')) {
            abort(403, 'Bạn không có quyền in hóa đơn này!');
        }
        return view('pos.print-invoice', ['invoice' => $invoice]);
    })->name('pos.print');
});

// Marketing / Hero Landing
Route::get('/welcome', HeroSection::class)->name('welcome');
