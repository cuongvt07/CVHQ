{{-- Xem nhanh hóa đơn vừa tạo (modal ngay trong POS) --}}
@if($quickInvoice)
    <div class="fixed inset-0 z-[10000] flex items-center justify-center p-3 bg-black/50" wire:click.self="closeInvoice" wire:key="quick-invoice-modal">
        <div class="w-full max-w-lg max-h-[90vh] flex flex-col bg-white rounded-2xl shadow-2xl overflow-hidden">
            <div class="flex items-center gap-2 px-4 py-3 border-b border-slate-200">
                <div class="min-w-0 flex-1">
                    <div class="text-sm font-black text-slate-900">{{ $quickInvoice->invoice_code }}</div>
                    <div class="text-[11px] text-slate-500">
                        {{ $quickInvoice->created_at?->format('d/m/Y H:i') }} · {{ $quickInvoice->customer?->name ?: 'Khách lẻ' }}
                        @if(in_array($quickInvoice->status, ['Cancelled', 'Returned'], true))
                            · <b class="text-rose-600">{{ $quickInvoice->status === 'Cancelled' ? 'Đã hủy' : 'Đã trả hàng' }}</b>
                        @endif
                    </div>
                </div>
                <a href="{{ route('pos.print', $quickInvoice->id) }}" target="_blank" rel="noopener"
                   class="px-3 py-1.5 rounded-lg bg-electric-blue text-white text-xs font-bold hover:opacity-90">In hóa đơn</a>
                <button type="button" wire:click="closeInvoice" class="w-8 h-8 rounded-lg hover:bg-slate-100 text-slate-500 text-xl leading-none">×</button>
            </div>

            <div class="flex-1 min-h-0 overflow-y-auto">
                <table class="w-full text-left">
                    <thead class="bg-slate-50 sticky top-0">
                        <tr class="text-[10px] font-black text-slate-500 uppercase">
                            <th class="px-3 py-2">Sản phẩm</th>
                            <th class="px-2 py-2 text-right">SL</th>
                            <th class="px-2 py-2 text-right">Đơn giá</th>
                            <th class="px-3 py-2 text-right">Thành tiền</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($quickInvoice->items as $it)
                            <tr class="text-xs">
                                <td class="px-3 py-2">
                                    <div class="font-bold text-slate-800">{{ $it->product_name }}</div>
                                    <div class="text-[10px] text-electric-blue font-mono">{{ $it->sku }}</div>
                                </td>
                                <td class="px-2 py-2 text-right font-bold">{{ $it->quantity }}</td>
                                <td class="px-2 py-2 text-right text-slate-600">{{ number_format($it->unit_price) }}</td>
                                <td class="px-3 py-2 text-right font-bold text-slate-900">{{ number_format($it->final_price) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="px-4 py-3 border-t border-slate-200 bg-slate-50 text-xs space-y-1">
                <div class="flex justify-between text-slate-500"><span>Tổng tiền hàng</span><span>{{ number_format($quickInvoice->total_amount) }}đ</span></div>
                @if($quickInvoice->discount_amount > 0)
                    <div class="flex justify-between text-slate-500"><span>Giảm giá</span><span>-{{ number_format($quickInvoice->discount_amount) }}đ</span></div>
                @endif
                @if($quickInvoice->extra_fee > 0)
                    <div class="flex justify-between text-slate-500"><span>{{ $quickInvoice->extra_fee_name ?: 'Phụ thu' }}</span><span>{{ number_format($quickInvoice->extra_fee) }}đ</span></div>
                @endif
                <div class="flex justify-between text-sm font-black text-slate-900"><span>Khách cần trả</span><span>{{ number_format($quickInvoice->final_amount) }}đ</span></div>
            </div>
        </div>
    </div>
@endif
