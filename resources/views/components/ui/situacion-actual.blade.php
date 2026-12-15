{{-- Caja actual (hoy): no depende de los filtros del reporte. Uso: <x-ui.situacion-actual /> --}}
@php
    $disp = \App\Support\Caja::disponible();
    $cuentas = \App\Support\Caja::cuentas();
    $porEntrar = (float) collect($cuentas)->sum('pendiente');
    $desg = \App\Support\Caja::deudaPersonalDesglose();
    $o = \App\Support\Caja::desglose();
    $debo = (float) $desg['realizada'];
    $meDeben = (float) \App\Models\Contrato::where('saldo_pendiente', '>', 0)
        ->whereHas(
            'evento',
            fn($q) => \App\Support\Caja::soloOcurridos($q->where('estado', '!=', 'Cancelado'), 'eventos'),
        )
        ->sum('saldo_pendiente');
    // Lo que falta por entrar a las cuentas aparte (minibús, sonido...) no es libre: se descuenta de lo que me deben
    $resultado = $disp['disponible'] - $debo + $meDeben - $porEntrar;
    $bs = fn($n) => 'Bs ' . number_format((float) $n, 2);
@endphp

<div class="rounded-lg border-2 border-rose-500/60 bg-surface-card overflow-hidden">
    <div
        class="px-3 py-1.5 bg-rose-500/10 text-sm font-bold text-rose-700 dark:text-rose-400 flex items-center justify-between gap-2">
        <span><i class="fa-solid fa-cash-register mr-1.5"></i>Caja actual (hoy)</span>
        <span class="text-xs">no depende de los filtros</span>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-outline">
        {{-- Lo que tengo --}}
        <div class="px-3 py-2 text-sm font-bold">
            <div class="text-xs text-ink-secondary">Tengo en caja</div>
            <div class="text-2xl tabular-nums leading-tight text-emerald-700 dark:text-emerald-400">
                {{ $bs($disp['disponible']) }}</div>
            <div class="text-xs text-ink-secondary">Efectivo {{ number_format($disp['efectivo'], 2) }} - QR
                {{ number_format($disp['qr'], 2) }}@foreach ($disp['cuentas'] as $cu)
                    @if ($cu['reservado'] > 0)
                        - {{ $cu['nombre'] }} (aparte) {{ number_format($cu['reservado'], 2) }}
                    @endif
                @endforeach
            </div>
            <div class="mt-1.5 grid grid-cols-1 sm:grid-cols-2 gap-2 items-start">
                @foreach ($cuentas as $fF)
                    @php [$nomF, $icF, $claveF] = [$fF['nombre'], $fF['icono'], $fF['clave']]; @endphp
                    <details class="rounded-md border border-outline bg-surface-sunken px-2 py-1 group">
                        <summary class="list-none cursor-pointer">
                            <div class="flex items-center justify-between text-[11px] text-ink-secondary"><span><i
                                        class="fa-solid {{ $icF }} mr-1"></i>{{ $nomF }}</span><i
                                    class="fa-solid fa-chevron-down text-[9px] text-ink-muted transition-transform group-open:rotate-180"></i>
                            </div>
                            <div
                                class="text-sm tabular-nums leading-tight {{ $fF['saldo'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400' }}">
                                {{ $bs($fF['saldo']) }}</div>
                            <div class="text-[10px] text-ink-secondary">entró {{ number_format($fF['acumulado'], 0) }} -
                                salió {{ number_format($fF['entregado'] + $fF['gastado'], 0) }}</div>
                            <div class="text-[10px] text-ink-secondary">pagado {{ number_format($fF['entregado'], 0) }}
                                (Efec. {{ number_format($fF['entregado_ef'], 0) }} - QR
                                {{ number_format($fF['entregado_qr'], 0) }}) - gastos
                                {{ number_format($fF['gastado'], 0) }}</div>
                        </summary>
                        <div class="mt-1 pt-1 border-t border-outline text-[11px] space-y-0.5">
                            @forelse (\App\Support\Caja::gastosFondo($claveF) as $g)
                                <div class="flex items-center justify-between gap-2">
                                    <span
                                        class="truncate text-ink-secondary">{{ \Carbon\Carbon::parse($g->fecha)->format('d/m') }}
                                        - {{ $g->concepto }}</span>
                                    <span class="tabular-nums text-rose-700 dark:text-rose-400">-
                                        {{ number_format($g->monto, 2) }}</span>
                                </div>
                            @empty
                                <div class="text-ink-muted">Sin gastos registrados.</div>
                            @endforelse
                            <div class="flex items-center justify-between gap-2 border-t border-outline pt-0.5">
                                <span class="text-ink-secondary">Ya recibió (pagos)</span>
                                <span
                                    class="tabular-nums text-ink-primary">{{ number_format($fF['entregado'], 2) }}</span>
                            </div>
                        </div>
                    </details>
                @endforeach
            </div>
            <div class="mt-1.5 text-[11px] text-ink-secondary">Entre las {{ count($cuentas) + 1 }} cajas: <b
                    class="tabular-nums text-ink-primary">{{ $bs($disp['dinero_total']) }}</b> (= lo que hay en caja;
                libre {{ number_format($disp['disponible'], 2) }}@foreach ($disp['cuentas'] as $cu)
                    + {{ $cu['nombre'] }} {{ number_format($cu['total'], 2) }}
                @endforeach)</div>
            <details class="mt-1.5 text-xs text-ink-secondary">
                <summary class="cursor-pointer text-rose-700 dark:text-rose-400">¿Cómo se calcula?</summary>
                <div class="mt-1 space-y-0.5 tabular-nums">
                    <div class="flex justify-between"><span>Cobrado a clientes (desde siempre)</span><span
                            class="text-emerald-700 dark:text-emerald-400">+
                            {{ number_format($o['cobros'], 2) }}</span></div>
                    @if ($o['extra'] > 0)
                        <div class="flex justify-between"><span>Ingresos extra</span><span
                                class="text-emerald-700 dark:text-emerald-400">+
                                {{ number_format($o['extra'], 2) }}</span></div>
                    @endif
                    <div class="flex justify-between"><span>Gastos</span><span
                            class="text-rose-700 dark:text-rose-400">− {{ number_format($o['gastos'], 2) }}</span>
                    </div>
                    <div class="flex justify-between"><span>Pagado al personal</span><span
                            class="text-rose-700 dark:text-rose-400">− {{ number_format($o['personal'], 2) }}</span>
                    </div>
                    @if (abs($o['fondo']) > 0.005)
                        <div class="flex justify-between"><span>Fondo común</span><span
                                class="text-rose-700 dark:text-rose-400">− {{ number_format($o['fondo'], 2) }}</span>
                        </div>
                    @endif
                    @foreach ($disp['cuentas'] as $cu)
                        @if ($cu['reservado'] > 0)
                            <div class="flex justify-between"><span>Cuenta aparte: {{ $cu['nombre'] }}</span><span
                                    class="text-rose-700 dark:text-rose-400">−
                                    {{ number_format($cu['reservado'], 2) }}</span></div>
                        @endif
                    @endforeach
                </div>
            </details>
        </div>

        {{-- Si cobro y pago lo que ya se hizo --}}
        <div class="px-3 py-2 text-sm font-bold">
            <div class="text-xs text-ink-secondary mb-1">Si cobro y pago todo lo de los shows ya hechos</div>
            <div class="flex justify-between py-0.5"><span class="text-ink-secondary">Tengo en caja</span><span
                    class="tabular-nums text-ink-primary">{{ $bs($disp['disponible']) }}</span></div>
            <div class="flex justify-between py-0.5"><span class="text-ink-secondary">+ Me deben los
                    clientes</span><span class="tabular-nums text-sky-700 dark:text-sky-400">+
                    {{ $bs($meDeben) }}</span></div>
            <div class="flex justify-between py-0.5"><span class="text-ink-secondary">- Debo al personal</span><span
                    class="tabular-nums text-amber-700 dark:text-amber-400">- {{ $bs($debo) }}</span></div>
            @if ($porEntrar > 0.001)
                <div class="flex justify-between py-0.5"><span class="text-ink-secondary">- Es de las cuentas aparte (de
                        lo que me deben)</span><span class="tabular-nums text-amber-700 dark:text-amber-400">-
                        {{ $bs($porEntrar) }}</span></div>
            @endif
            <div
                class="mt-1 pt-1 border-t border-outline flex justify-between text-base {{ $resultado >= 0 ? 'text-emerald-800 dark:text-emerald-300' : 'text-rose-800 dark:text-rose-300' }}">
                <span>{{ $resultado >= 0 ? 'Me quedaría' : 'Me faltaría' }}</span><span
                    class="tabular-nums">{{ $bs(abs($resultado)) }}</span>
            </div>
        </div>
    </div>
</div>