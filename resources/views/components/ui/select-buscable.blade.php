{{-- Lista desplegable con buscador. Uso: <x-ui.select-buscable model="cliente_id" :options="[['id'=>1,'label'=>'Juan']]" placeholder="Todos los clientes" /> --}}
@props(['model', 'options' => [], 'placeholder' => 'Todos'])
<div class="relative flex-1 min-w-[150px]" x-data="{
    open: false,
    q: '',
    val: @entangle($model).live,
    opts: @js(array_values($options)),
    get label() { const o = this.opts.find(x => String(x.id) === String(this.val)); return o ? o.label : ''; },
    get lista() { const t = this.q.trim().toLowerCase(); return t ? this.opts.filter(x => String(x.label).toLowerCase().includes(t)) : this.opts; },
    pick(id) { this.val = id;
        this.open = false;
        this.q = ''; }
}" @click.outside="open = false"
    @keydown.escape.window="open = false">
    <button type="button" @click="open = !open; $nextTick(() => open && $refs.buscar.focus())"
        class="h-8 w-full px-3 flex items-center justify-between gap-2 bg-surface-sunken border border-outline rounded-lg text-sm text-ink-primary hover:border-gold-500 focus:border-gold-500 focus:outline-none transition-colors">
        <span class="truncate" :class="val ? 'font-bold' : 'text-ink-secondary'"
            x-text="val ? label : '{{ $placeholder }}'"></span>
        <span class="flex items-center gap-1.5 shrink-0">
            <i x-show="val" @click.stop="pick('')"
                class="fa-solid fa-xmark text-xs text-ink-muted hover:text-rose-600" title="Quitar filtro"></i>
            <i class="fa-solid fa-chevron-down text-[10px] text-ink-muted"></i>
        </span>
    </button>
    <div x-show="open" x-cloak x-transition.opacity
        class="absolute left-0 right-0 top-full mt-1 z-30 rounded-lg border border-outline bg-surface-card shadow-xl overflow-hidden min-w-[220px]">
        <div class="p-1.5 border-b border-outline">
            <input x-ref="buscar" x-model="q" type="search" placeholder="Buscar..."
                class="h-8 w-full px-2.5 bg-surface-sunken border border-outline rounded-md text-sm text-ink-primary focus:border-gold-500 focus:outline-none">
        </div>
        <ul class="max-h-60 overflow-y-auto text-sm">
            <li><button type="button" @click="pick('')"
                    class="w-full text-left px-3 py-1.5 text-ink-secondary hover:bg-gold-500/10">{{ $placeholder }}</button>
            </li>
            <template x-for="o in lista" :key="o.id">
                <li><button type="button" @click="pick(o.id)"
                        class="w-full text-left px-3 py-1.5 text-ink-primary hover:bg-gold-500/10"
                        :class="String(o.id) === String(val) ? 'font-bold bg-gold-500/10' : ''"
                        x-text="o.label"></button></li>
            </template>
            <li x-show="lista.length === 0" class="px-3 py-2 text-ink-secondary">Sin resultados</li>
        </ul>
    </div>
</div>