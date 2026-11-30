@props(['src', 'size' => 'w-8 h-8', 'big' => 280])
{{-- Ảnh nhỏ, di chuột vào thì phóng to (popup fixed teleport ra body để không bị bảng/dropdown cắt). --}}
<span x-data="{ show: false, x: 0, y: 0,
        move(e) {
            const w = {{ (int) $big }}, h = {{ (int) $big }}, m = 16;
            let x = e.clientX + m, y = e.clientY + m;
            if (x + w > window.innerWidth) x = e.clientX - w - m;
            if (y + h > window.innerHeight) y = Math.max(4, window.innerHeight - h - 4);
            this.x = Math.max(4, x); this.y = y;
        } }"
      @mouseenter="show = true; move($event)" @mousemove="move($event)" @mouseleave="show = false"
      class="inline-block shrink-0">
    <img src="{{ $src }}" loading="lazy" {{ $attributes->merge(['class' => $size . ' rounded-lg object-cover border border-slate-100']) }}>
    <template x-teleport="body">
        <div x-show="show" x-cloak
             class="fixed z-[10060] pointer-events-none bg-white p-1 rounded-xl shadow-2xl border border-slate-200"
             :style="`left:${x}px; top:${y}px`">
            <img src="{{ $src }}" style="width: {{ (int) $big }}px; height: {{ (int) $big }}px;" class="object-contain rounded-lg bg-slate-50">
        </div>
    </template>
</span>
