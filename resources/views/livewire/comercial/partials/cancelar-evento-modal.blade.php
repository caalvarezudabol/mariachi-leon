{{-- Modal al cancelar un evento con cobros: qué pasa con el dinero --}}
@if ($modalCancelOpen && $cancel_evento_id)
    @php
        $bsC = fn($v) => 'Bs ' . number_format((float) $v, 2);
        $cobradoC = (float) $cancel_cobrado;
        $devC =
            $cancel_modo === 'todo'
                ? $cobradoC
                : ($cancel_modo === 'parte' && is_numeric($cancel_monto)
                    ? (float) $cancel_monto
                    : 0.0);
        $quedaC = max(0, $cobradoC - $devC);
    @endphp
    <form wire:submit.prevent="confirmarCancelacion">
        <x-ui.modal icon="fa-solid fa-ban" title="Cancelar evento" maxWidth="max-w-md" onClose="cerrarCancelar">
            <div class="px-5 py-4 space-y-3">
                @if ($cobradoC <= 0.001)
                    <p class="text-sm text-ink-secondary -mt-1">¿Cancelar este evento? Dejará de ocupar la agenda. No
                        tiene cobros registrados.</p>
                @else
                    <p class="text-sm text-ink-secondary -mt-1">El cliente ya pagó <b
                            class="text-ink-primary">{{ $bsC($cobradoC) }}</b>. ¿Qué se hace con ese dinero?</p>

                    <div class="space-y-1.5">
                        @foreach (['todo' => 'Devolver todo', 'parte' => 'Devolver una parte', 'quedarse' => 'Se queda en caja (no se devuelve)'] as $k => $txt)
                            <label
                                class="flex items-center gap-2 px-3 h-10 rounded-lg border cursor-pointer text-sm font-semibold transition-colors
                            {{ $cancel_modo === $k ? 'border-gold-500 bg-gold-500/10 text-ink-primary' : 'border-outline bg-surface-card text-ink-secondary hover:border-gold-500/50' }}">
                                <input type="radio" value="{{ $k }}" wire:model.live="cancel_modo"
                                    class="accent-amber-500">
                                {{ $txt }}
                            </label>
                        @endforeach
                    </div>

                @endif

                @if ($cobradoC > 0.001 && $cancel_modo === 'parte')
                    <div>
                        <label class="block text-sm font-semibold text-ink-primary mb-1">¿Cuánto se devuelve? <span
                                class="text-red-500">*</span></label>
                        <div class="relative">
                            <input type="number" step="0.01" inputmode="decimal"
                                wire:model.live.debounce.300ms="cancel_monto" autofocus
                                class="w-full h-11 pl-4 pr-12 bg-surface-sunken border border-outline rounded-lg text-lg font-bold text-ink-primary tabular-nums focus:border-gold-500 focus:outline-none">
                            <span class="absolute right-4 top-1/2 -translate-y-1/2 text-sm text-ink-secondary">Bs</span>
                        </div>
                        @error('cancel_monto')
                            <p class="text-xs text-red-500 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                @if ($devC > 0.001)
                    <div>
                        <label class="block text-sm font-semibold text-ink-primary mb-1">¿De dónde salió la
                            devolución?</label>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (['EFECTIVO' => ['Efectivo', 'fa-money-bill-wave'], 'QR' => ['QR', 'fa-qrcode']] as $m => [$lbl, $ic])
                                <button type="button" wire:click="$set('cancel_metodo', '{{ $m }}')"
                                    class="h-10 rounded-lg border text-sm font-semibold flex items-center justify-center gap-2 transition-colors
                                        {{ $cancel_metodo === $m ? 'border-gold-500 bg-gold-500/10 text-ink-primary' : 'border-outline bg-surface-card text-ink-secondary hover:border-gold-500/50' }}">
                                    <i class="fa-solid {{ $ic }}"></i> {{ $lbl }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink-primary mb-1">Fecha de la devolución</label>
                        <input type="date" wire:model="cancel_fecha" max="{{ now()->toDateString() }}"
                            class="w-full h-10 px-3 bg-surface-sunken border border-outline rounded-lg text-sm text-ink-primary focus:border-gold-500 focus:outline-none">
                        @error('cancel_fecha')
                            <p class="text-xs text-red-500 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                @if ($cobradoC > 0.001)
                    <div class="rounded-lg bg-surface-sunken px-3 py-2 text-sm font-bold space-y-0.5">
                        <div class="flex justify-between"><span class="text-ink-secondary">Se devuelve al
                                cliente</span><span
                                class="tabular-nums text-rose-700 dark:text-rose-400">{{ $bsC($devC) }}</span></div>
                        <div class="flex justify-between"><span class="text-ink-secondary">Se queda en caja</span><span
                                class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ $bsC($quedaC) }}</span>
                        </div>
                    </div>
                @endif
            </div>

            <x-slot:footer>
                <x-ui.button type="button" variant="secondary" wire:click="cerrarCancelar">
                    <i class="fa-solid fa-arrow-left"></i>
                    <span>Volver</span>
                </x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="confirmarCancelacion"
                    :disabled="$cancel_modo === 'parte' && (!is_numeric($cancel_monto) || (float) $cancel_monto <= 0 || (float) $cancel_monto >= $cobradoC)">
                    <i class="fa-solid fa-check" wire:loading.remove wire:target="confirmarCancelacion"></i>
                    <i class="fa-solid fa-spinner fa-spin" wire:loading wire:target="confirmarCancelacion"></i>
                    <span>Cancelar evento</span>
                </x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    </form>
@endif