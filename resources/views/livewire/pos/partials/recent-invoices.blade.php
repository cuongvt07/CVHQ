{{-- Thanh top POS: 3 hóa đơn vừa tạo gần nhất của người dùng — xem nhanh / in ngay, không cần chuyển cửa sổ. --}}
<div class="flex items-center gap-1.5 min-w-0 overflow-x-auto">
    @forelse($recentInvoices as $ri)
        @php $riBad = in_array($ri->status, ['Cancelled', 'Returned'], true); @endphp
        <div wire:key="recent-inv-{{ $ri->id }}"
             class="flex items-center gap-1 shrink-0 pl-1.5 pr-0.5 py-px rounded {{ $riBad ? 'border-2 border-rose-400 bg-rose-50' : 'border-2 border-emerald-400 bg-emerald-50' }}"
             title="{{ $ri->invoice_code }} · {{ $ri->customer?->name ?: 'Khách lẻ' }} · {{ number_format($ri->final_amount) }}đ">
            <button type="button" wire:click="viewInvoice({{ $ri->id }})" class="flex items-center gap-1 text-left">
                <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="{{ $riBad ? 'text-rose-500' : 'text-electric-blue' }} shrink-0"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h5"/></svg>
                <span class="text-[10px] font-black leading-tight {{ $riBad ? 'text-rose-600 line-through' : 'text-slate-800' }}">{{ $ri->invoice_code }}</span>
                <span class="hidden xl:inline text-[10px] font-bold text-slate-500">{{ number_format($ri->final_amount) }}đ</span>
                <span class="hidden 2xl:inline text-[9px] text-slate-400">{{ $ri->created_at?->format('H:i') }}</span>
            </button>
            <a href="{{ route('pos.print', $ri->id) }}" target="_blank" rel="noopener" title="In hóa đơn"
               class="w-5 h-5 flex items-center justify-center rounded text-slate-400 hover:text-white hover:bg-electric-blue transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
            </a>
        </div>
    @empty
        <span class="text-[10px] text-slate-400">Chưa có hóa đơn nào</span>
    @endforelse
    @if(auth()->user()?->hasPermission('invoices'))
        <a href="{{ route('invoices') }}" target="_blank" rel="noopener" class="shrink-0 text-[10px] font-bold text-electric-blue hover:underline whitespace-nowrap">Xem tất cả →</a>
    @endif
</div>
