<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <!-- Favicon (SVG nội tuyến: nền xanh thương hiệu + chữ C) -->
        <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 64 64%22><rect width=%2264%22 height=%2264%22 rx=%2214%22 fill=%22%230088CC%22/><text x=%2232%22 y=%2246%22 font-family=%22Arial,Helvetica,sans-serif%22 font-size=%2242%22 font-weight=%22bold%22 fill=%22%23ffffff%22 text-anchor=%22middle%22>C</text></svg>">

        <title>{{ $title ?? (\App\Models\SystemSetting::get('app_name', 'KIOT CVHQ') . ' - Hệ thống Quản lý Bán hàng') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Geist:wght@100..900&family=Inter:ital,opsz,wght@0,14..32,100..900;1,14..32,100..900&display=swap" rel="stylesheet">

        <!-- Scripts & Styles -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="antialiased bg-white text-slate-900 selection:bg-electric-blue selection:text-white overflow-hidden h-dvh"
          x-data="{
            sidebarHidden: @json(request()->routeIs('pos')) || window.innerWidth < 1024
          }">

        <div class="flex h-full w-full">
            <!-- Mobile Sidebar Overlay (chỉ hiện khi sidebar mở trên mobile) -->
            <div x-show="!sidebarHidden"
                 x-transition:enter="transition-opacity ease-linear duration-300"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 x-transition:leave="transition-opacity ease-linear duration-300"
                 x-transition:leave-start="opacity-100"
                 x-transition:leave-end="opacity-0"
                 @click="sidebarHidden = true"
                 class="fixed inset-0 bg-slate-900/60 z-[50] lg:hidden"></div>

            <!-- Persistent Sidebar -->
            <x-sidebar />

            <div class="flex-1 flex flex-col min-w-0 h-full overflow-hidden">
                <!-- Persistent Header -->
                <x-topbar />

                <!-- Scrollable Main Content -->
                <main class="flex-1 overflow-y-auto custom-scrollbar relative bg-white px-1.5 md:px-0">
                    {{ $slot }}
                </main>
            </div>
        </div>

        @livewireScripts
        {{-- Tìm kiếm không "đơ": khi đang gõ/đang chờ server trả kết quả thì ẩn kết quả cũ (không hiện kết quả thiếu/cũ), có chỉ báo "Đang tìm…".
             Chỉ xóa cờ khi phản hồi của server đã bao phủ lần gõ cuối cùng. --}}
        <style>
            .js-search-results { transition: opacity .12s; }
            html[data-searching] .js-search-results { opacity: 0; pointer-events: none; }
            .js-search-indicator { display: none; }
            html[data-searching] .js-search-indicator { display: flex; }
        </style>
        <script>
            (function () {
                if (window.__searchGuard) return;
                window.__searchGuard = true;
                var root = document.documentElement, lastInput = 0, startedAt = 0, safety = null;
                var isSearchInput = function (el) {
                    if (!el || !el.attributes) return false;
                    for (var i = 0; i < el.attributes.length; i++) {
                        var a = el.attributes[i];
                        if (a.name.indexOf('wire:model') === 0 && a.name.indexOf('.live') > -1 && (a.value === 'search' || a.value === 'boxCode')) return true;
                    }
                    return false;
                };
                var clear = function () { root.removeAttribute('data-searching'); clearTimeout(safety); };
                document.addEventListener('input', function (e) {
                    if (!isSearchInput(e.target)) return;
                    lastInput = Date.now();
                    root.setAttribute('data-searching', '1');
                    clearTimeout(safety);
                    safety = setTimeout(clear, 20000); // an toàn: không bao giờ treo ẩn mãi nếu mất mạng
                });
                document.addEventListener('livewire:init', function () {
                    Livewire.hook('commit', function (ctx) {
                        var began = Date.now();
                        ctx.succeed(function () {
                            requestAnimationFrame(function () { if (lastInput <= began) clear(); });
                        });
                        ctx.fail(function () { if (lastInput <= began) clear(); });
                    });
                });
            })();
        </script>
        <x-notification />

        {{-- Chuông thông báo đơn WooCommerce (poll + kêu khi có đơn mới) --}}
        @auth
            @if(auth()->user()?->hasPermission('invoices') || auth()->user()?->hasPermission('pos'))
                @livewire('wp.wp-order-bell')
            @endif

            {{-- Nút chấm công check-in/check-out (mọi nhân viên) --}}
            @livewire('attendance.check-in-button')
        @endauth

        <!-- Global Loading Bar -->
        {{-- Loading bar removed per user request — gây ồn khi search/filter --}}

        <script>
            // Silence Livewire null-shape rejections from aborted/superseded requests
            // (typing fires N requests, prior N-1 get aborted → noisy unhandledrejection)
            window.addEventListener('unhandledrejection', (e) => {
                const r = e.reason;
                if (r && typeof r === 'object'
                    && r.status === null
                    && r.body === null
                    && r.json === null
                    && r.errors === null) {
                    e.preventDefault();
                    if (window.__DEBUG_LIVEWIRE) console.debug('[livewire] aborted request swallowed', r);
                }
            });
        </script>

        <!-- Global Motion Blur Overlay -->
        <div class="fixed top-0 left-0 w-full h-[1px] bg-gradient-to-r from-transparent via-electric-blue/10 to-transparent z-[100] pointer-events-none opacity-50"></div>
    </body>
</html>
