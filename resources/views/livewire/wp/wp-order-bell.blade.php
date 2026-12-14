{{-- Bộ theo dõi đơn WP ẩn: định kỳ đồng bộ, kêu chuông khi có đơn mới.
     Hiển thị thông báo đơn WP nằm ở chuông topbar (tab "Đơn WP"). --}}
<div wire:poll.10s="tick"
     x-data="{
        beep() {
            try {
                const ctx = new (window.AudioContext || window.webkitAudioContext)();
                [880, 1175, 1568].forEach((f, i) => {
                    const o = ctx.createOscillator(); const g = ctx.createGain();
                    o.type = 'sine'; o.frequency.value = f; o.connect(g); g.connect(ctx.destination);
                    const t = ctx.currentTime + i * 0.16;
                    g.gain.setValueAtTime(0.001, t);
                    g.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
                    g.gain.exponentialRampToValueAtTime(0.001, t + 0.15);
                    o.start(t); o.stop(t + 0.16);
                });
            } catch (e) {}
        }
     }"
     x-on:wp-new-order.window="beep()"
     x-init="if (@js(count($popup)) > 0) beep()">

    {{-- Popup đơn Mail (WP) mới: bắt buộc bấm xác nhận để nhân viên không bỏ sót / gọi khách trễ --}}
    @if(!empty($popup))
        <div class="fixed inset-0 z-[10100] flex items-center justify-center p-3 bg-black/60" wire:key="wp-popup">
            <div class="w-full max-w-lg max-h-[92vh] flex flex-col bg-white rounded-2xl shadow-2xl overflow-hidden border-4 border-rose-500">
                <div class="px-4 py-3 bg-rose-500 text-white flex items-center gap-2">
                    <span class="relative flex h-3 w-3"><span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-white opacity-75"></span><span class="relative inline-flex rounded-full h-3 w-3 bg-white"></span></span>
                    <div class="font-black text-sm uppercase tracking-wide">Có {{ count($popup) }} đơn Mail mới — gọi khách ngay!</div>
                </div>

                <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-3 bg-slate-50">
                    @foreach($popup as $o)
                        <div wire:key="wp-popup-{{ $o['id'] }}" class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-sm font-black text-slate-900 truncate">{{ $o['name'] }}</div>
                                    <div class="text-[11px] text-slate-400">Đơn #{{ $o['number'] }} · {{ $o['time'] }}</div>
                                </div>
                                <div class="text-base font-black text-electric-blue whitespace-nowrap">{{ number_format($o['total']) }}đ</div>
                            </div>

                            @if(!empty($o['phone']))
                                <a href="tel:{{ preg_replace('/\s+/', '', $o['phone']) }}"
                                   class="mt-2 flex items-center justify-center gap-2 rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white py-2 text-base font-black tracking-wide">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                                    {{ $o['phone'] }}
                                </a>
                            @endif

                            @if(!empty($o['address']))
                                <div class="mt-2 text-[12px] text-slate-600"><span class="font-bold text-slate-500">Địa chỉ:</span> {{ $o['address'] }}</div>
                            @endif

                            <ul class="mt-2 space-y-0.5 text-[12px] text-slate-700">
                                @foreach($o['items'] as $it)
                                    <li class="flex gap-2"><span class="font-black text-slate-900 shrink-0">{{ $it['qty'] }}×</span><span class="min-w-0">{{ $it['name'] }} @if($it['sku'])<span class="font-mono text-[10px] text-electric-blue">{{ $it['sku'] }}</span>@endif</span></li>
                                @endforeach
                            </ul>

                            @if(!empty($o['note']))
                                <div class="mt-2 rounded-lg bg-amber-50 border border-amber-200 px-2 py-1 text-[12px] text-amber-800"><b>Ghi chú khách:</b> {{ $o['note'] }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>

                <div class="px-3 py-3 border-t border-slate-200 bg-white flex gap-2">
                    <a href="{{ route('wp.orders') }}" target="_blank" rel="noopener" wire:click="dismissPopup"
                       class="flex-1 text-center rounded-lg bg-electric-blue text-white py-2.5 text-sm font-black hover:opacity-90">Mở đơn để xử lý</a>
                    <button type="button" wire:click="dismissPopup"
                            class="px-4 rounded-lg border border-slate-300 text-slate-600 text-sm font-bold hover:bg-slate-100">Đã nhận</button>
                </div>
            </div>
        </div>
    @endif
</div>
