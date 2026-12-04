@php
    $presets = ['este_mes' => 'Este mes', 'mes_anterior' => 'Mes anterior', 'este_ano' => 'Este año', 'todo' => 'Todo'];
    $campoFiltro =
        'h-8 px-3 bg-surface-sunken border border-outline rounded-lg text-sm text-ink-primary focus:border-gold-500 focus:outline-none transition-colors';
    $paramsExport = [
        'inicio' => $fecha_inicio,
        'fin' => $fecha_fin,
        'cliente_id' => $cliente_id,
        'evento_id' => $evento_id,
        'servicio_id' => $servicio_id,
        'tipo' => $tipo_balance,
    ];
    // Datos reales del período: lo que entró y lo que salió de verdad (no lo "asignado")
    $ingresos = (float) ($kpis['total_ingresos_consolidados'] ?? 0);
    $egresos =
        (float) ($kpis['total_pagado_participantes'] ?? 0) +
        (float) ($kpis['total_gastos_eventos'] ?? 0) +
        (float) ($kpis['total_gastos_operativos'] ?? 0);
    $resultado = $ingresos - $egresos;
    $bs = fn($n) => 'Bs ' . number_format((float) $n, 2);
    $n0 = fn($n) => number_format((float) $n, 0);
    $cantidadFila = match ($tipo_balance) {
        'por_evento' => $balancesEventos->count(),
        'gastos_operativos' => $gastosOperativos->count(),
        default => null,
    };
    $optClientes = $clientes->map(fn($c) => ['id' => $c->id, 'label' => $c->nombre_completo])->all();
    $optEventos = $eventosLista->map(fn($e) => ['id' => $e->id, 'label' => $e->codigo_evento])->all();
    $optServicios = $servicios->map(fn($s) => ['id' => $s->id, 'label' => $s->nombre])->all();
    $hayFiltros = $cliente_id || $evento_id || $servicio_id || $buscar !== '';
    $maxEvo = max(1, collect($evolucion)->flatMap(fn($m) => [$m['ing'], $m['egr']])->max() ?? 1);
    $maxServ = max(1, (float) ($porServicio->max('total') ?? 1));
    $maxCat = max(1, (float) ($gastosPorCategoria->max('total') ?? 1));
@endphp

<div class="space-y-3">
    <x-ui.panel>
        {{-- Cabecera --}}
        <x-slot:header>
            <div class="flex items-center gap-2.5 min-w-0">
                <i class="fa-solid fa-chart-line text-lg text-gold-600 dark:text-gold-400"></i>
                <h1 class="text-base font-bold text-ink-primary truncate">Informe financiero</h1>
            </div>
            <div class="flex items-center gap-2">
                <x-ui.button size="sm" target="_blank"
                    href="{{ route('admin.reportes.financieros.pdf', $paramsExport) }}">
                    <i class="fa-solid fa-file-pdf"></i><span>PDF</span>
                </x-ui.button>
                <x-ui.button size="sm" variant="secondary" target="_blank"
                    href="{{ route('admin.reportes.financieros.excel', $paramsExport) }}">
                    <i class="fa-solid fa-file-excel"></i><span>Excel</span>
                </x-ui.button>
            </div>
        </x-slot:header>

        {{-- Filtros --}}
        <x-slot:filters>
            <div class="flex flex-col xl:flex-row xl:items-center gap-2">
                <x-ui.filter-chips>
                    <x-ui.filter-chip wire:click="$set('tipo_balance', 'consolidado')" :active="$tipo_balance === 'consolidado'"><i
                            class="fa-solid fa-chart-pie mr-1"></i>Resumen</x-ui.filter-chip>
                    <x-ui.filter-chip wire:click="$set('tipo_balance', 'por_evento')" :active="$tipo_balance === 'por_evento'"><i
                            class="fa-solid fa-list-ol mr-1"></i>Por evento</x-ui.filter-chip>
                    <x-ui.filter-chip wire:click="$set('tipo_balance', 'gastos_operativos')" :active="$tipo_balance === 'gastos_operativos'"><i
                            class="fa-solid fa-receipt mr-1"></i>Gastos</x-ui.filter-chip>
                </x-ui.filter-chips>
                <x-ui.filter-chips>
                    @foreach ($presets as $clave => $texto)
                        <x-ui.filter-chip wire:click="aplicarPreset('{{ $clave }}')"
                            :active="$periodo_preset === $clave">{{ $texto }}</x-ui.filter-chip>
                    @endforeach
                </x-ui.filter-chips>
                @if ($tipo_balance !== 'consolidado')
                    <div class="relative flex-1 min-w-[180px]">
                        <i
                            class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-xs text-ink-muted"></i>
                        <input type="search" wire:model.live.debounce.300ms="buscar"
                            placeholder="{{ $tipo_balance === 'por_evento' ? 'Buscar cliente, evento o servicio...' : 'Buscar concepto, proveedor o categoría...' }}"
                            class="{{ $campoFiltro }} w-full pl-8">
                    </div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 mt-2">
                <input type="date" wire:model.live="fecha_inicio" title="Desde" class="{{ $campoFiltro }}">
                <input type="date" wire:model.live="fecha_fin" title="Hasta" class="{{ $campoFiltro }}">
                <x-ui.select-buscable model="cliente_id" :options="$optClientes" placeholder="Todos los clientes" />
                <x-ui.select-buscable model="evento_id" :options="$optEventos" placeholder="Todos los eventos" />
                <x-ui.select-buscable model="servicio_id" :options="$optServicios" placeholder="Todos los servicios" />
                @if ($hayFiltros || $periodo_preset !== 'este_mes')
                    <button type="button" wire:click="limpiar"
                        class="h-8 px-3 rounded-lg border border-outline bg-surface-card text-xs font-bold text-ink-secondary hover:text-rose-600 hover:border-rose-500/50"
                        title="Quitar todos los filtros">
                        <i class="fa-solid fa-rotate-left mr-1"></i>Limpiar
                    </button>
                @endif
            </div>
        </x-slot:filters>

        {{-- ===================== RESUMEN DEL PERÍODO (datos reales) ===================== --}}
        @if ($tipo_balance === 'consolidado')
            <div class="p-3 space-y-3">
                {{-- Franja de cifras --}}
                <div
                    class="grid grid-cols-2 lg:grid-cols-4 rounded-lg border border-outline overflow-hidden divide-x divide-y lg:divide-y-0 divide-outline">
                    <div class="px-3 py-1.5 bg-emerald-500/5">
                        <div class="text-[11px] font-bold text-ink-secondary">INGRESOS</div>
                        <div class="text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ $bs($ingresos) }}</div>
                        <div class="text-[11px] font-bold text-ink-secondary">Cobros {{ $n0($kpis['total_cobrado']) }} -
                            extra {{ $n0($kpis['total_ingresos_adicionales']) }}</div>
                    </div>
                    <div class="px-3 py-1.5 bg-rose-500/5">
                        <div class="text-[11px] font-bold text-ink-secondary">EGRESOS</div>
                        <div class="text-lg font-bold tabular-nums text-rose-700 dark:text-rose-400">
                            {{ $bs($egresos) }}</div>
                        <div class="text-[11px] font-bold text-ink-secondary">Personal
                            {{ $n0($kpis['total_pagado_participantes']) }} - gastos
                            {{ $n0($kpis['total_gastos_eventos'] + $kpis['total_gastos_operativos']) }}</div>
                    </div>
                    <div class="px-3 py-1.5">
                        <div class="text-[11px] font-bold text-ink-secondary">SALDO DEL PERÍODO</div>
                        <div
                            class="text-lg font-bold tabular-nums {{ $resultado >= 0 ? 'text-sky-700 dark:text-sky-400' : 'text-amber-700 dark:text-amber-400' }}">
                            {{ $resultado >= 0 ? '+' : '-' }}{{ $bs(abs($resultado)) }}</div>
                        <div class="text-[11px] font-bold text-ink-secondary">Ingresos − egresos</div>
                    </div>
                    <div class="px-3 py-1.5">
                        <div class="text-[11px] font-bold text-ink-secondary">PENDIENTE (de estos shows)</div>
                        <div class="text-sm font-bold tabular-nums text-sky-700 dark:text-sky-400">Por cobrar
                            {{ $bs($kpis['saldo_pendiente_clientes']) }}</div>
                        <div class="text-sm font-bold tabular-nums text-amber-700 dark:text-amber-400">Por pagar
                            {{ $bs($kpis['saldo_pendiente_participantes']) }}</div>
                    </div>
                </div>

                {{-- GRÁFICOS (desactivados por ahora para que todo quepa sin scroll). Para activarlos, quita este comentario.
                
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">
                    <div class="lg:col-span-2 rounded-lg border border-outline p-3">
                        <div class="flex items-center justify-between mb-2">
                            <h2 class="text-sm font-bold text-ink-primary">Entró y salió por mes</h2>
                            <div class="flex items-center gap-3 text-[11px] font-bold text-ink-secondary">
                                <span><i class="fa-solid fa-square text-emerald-500 mr-1"></i>Entró</span>
                                <span><i class="fa-solid fa-square text-rose-500 mr-1"></i>Salió</span>
                            </div>
                        </div>
                        <div class="flex items-end gap-2 h-32">
                            @foreach ($evolucion as $m)
                                <div class="flex-1 flex flex-col items-center justify-end h-full min-w-0">
                                    <div class="flex items-end gap-1 w-full justify-center flex-1">
                                        <div class="w-1/3 max-w-[22px] rounded-t bg-emerald-500" style="height: {{ max(2, $m['ing'] / $maxEvo * 100) }}%" title="Entró {{ $bs($m['ing']) }}"></div>
                                        <div class="w-1/3 max-w-[22px] rounded-t bg-rose-500" style="height: {{ max(2, $m['egr'] / $maxEvo * 100) }}%" title="Salió {{ $bs($m['egr']) }}"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="flex gap-2 mt-1">
                            @foreach ($evolucion as $m)
                                <div class="flex-1 text-center min-w-0">
                                    <div class="text-[11px] font-bold text-ink-primary">{{ $m['mes'] }}</div>
                                    <div class="text-[10px] font-bold tabular-nums text-emerald-700 dark:text-emerald-400 truncate">{{ $n0($m['ing']) }}</div>
                                    <div class="text-[10px] font-bold tabular-nums text-rose-700 dark:text-rose-400 truncate">{{ $n0($m['egr']) }}</div>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="rounded-lg border border-outline p-3 space-y-2">
                        <h2 class="text-sm font-bold text-ink-primary">Cobrado por servicio</h2>
                        @forelse ($porServicio as $ps)
                            <div>
                                <div class="flex justify-between gap-2 text-xs font-bold"><span class="truncate text-ink-primary">{{ $ps->nombre }}</span><span class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ $n0($ps->total) }}</span></div>
                                <div class="h-1.5 rounded bg-surface-sunken"><div class="h-1.5 rounded bg-emerald-500" style="width: {{ $ps->total / $maxServ * 100 }}%"></div></div>
                            </div>
                        @empty
                            <p class="text-xs font-bold text-ink-secondary">Sin cobros en este período.</p>
                        @endforelse
                    </div>
                </div>
                --}}

                {{-- Detalle --}}
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">
                    <div class="rounded-lg border border-outline overflow-hidden">
                        <h2
                            class="px-3 py-1 text-xs font-bold text-ink-primary bg-surface-sunken border-b border-outline">
                            <i class="fa-solid fa-file-contract mr-1.5 text-gold-600"></i>Clientes - shows del período
                        </h2>
                        <dl class="px-3 divide-y divide-outline text-xs font-bold">
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Total de los contratos</dt>
                                <dd class="tabular-nums text-ink-primary">{{ $bs($kpis['total_contratado']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Ya cobrado</dt>
                                <dd class="tabular-nums text-emerald-700 dark:text-emerald-400">
                                    {{ $bs($kpis['cobrado_de_contratos']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Me deben</dt>
                                <dd class="tabular-nums text-rose-700 dark:text-rose-400">
                                    {{ $bs($kpis['saldo_pendiente_clientes']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Ingresos extra</dt>
                                <dd class="tabular-nums text-ink-primary">
                                    {{ $bs($kpis['total_ingresos_adicionales']) }}</dd>
                            </div>
                        </dl>
                    </div>
                    <div class="rounded-lg border border-outline overflow-hidden">
                        <h2
                            class="px-3 py-1 text-xs font-bold text-ink-primary bg-surface-sunken border-b border-outline">
                            <i class="fa-solid fa-people-group mr-1.5 text-rose-600"></i>Personal - shows del período
                        </h2>
                        <dl class="px-3 divide-y divide-outline text-xs font-bold">
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Asignado (sin minibús)</dt>
                                <dd class="tabular-nums text-ink-primary">{{ $bs($kpis['asignado_sin_minibus']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Ya pagado</dt>
                                <dd class="tabular-nums text-emerald-700 dark:text-emerald-400">
                                    {{ $bs($kpis['pagado_shows_sin_minibus']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Se les debe</dt>
                                <dd class="tabular-nums text-rose-700 dark:text-rose-400">
                                    {{ $bs($kpis['saldo_pendiente_participantes']) }}</dd>
                            </div>
                            <div class="flex justify-between py-1">
                                <dt class="text-ink-secondary">Gastos de eventos</dt>
                                <dd class="tabular-nums text-amber-700 dark:text-amber-400">
                                    {{ $bs($kpis['total_gastos_eventos']) }}</dd>
                            </div>
                        </dl>
                    </div>
                    <div class="rounded-lg border border-outline overflow-hidden">
                        <h2
                            class="px-3 py-1 text-xs font-bold text-ink-primary bg-surface-sunken border-b border-outline">
                            <i class="fa-solid fa-receipt mr-1.5 text-amber-600"></i>Gastos operativos <span
                                class="text-ink-secondary">- {{ $bs($kpis['total_gastos_operativos']) }}</span></h2>
                        <div class="px-3 py-2 space-y-1.5">
                            @forelse ($gastosPorCategoria->take(5) as $gpc)
                                <div>
                                    <div class="flex justify-between gap-2 text-xs font-bold"><span
                                            class="truncate text-ink-primary">{{ $gpc->categoria }}</span><span
                                            class="tabular-nums text-rose-700 dark:text-rose-400">{{ $n0($gpc->total) }}</span>
                                    </div>
                                    <div class="h-1.5 rounded bg-surface-sunken">
                                        <div class="h-1.5 rounded bg-rose-500"
                                            style="width: {{ ($gpc->total / $maxCat) * 100 }}%"></div>
                                    </div>
                                </div>
                            @empty
                                <p class="text-xs font-bold text-ink-secondary">Sin gastos operativos en este período.
                                </p>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>

            {{-- ===================== RENTABILIDAD POR EVENTO ===================== --}}
        @elseif ($tipo_balance === 'por_evento')
            <div class="hidden md:block">
                <x-ui.table>
                    <x-slot:header>
                        <th class="px-3 py-2 border-r border-outline">Evento</th>
                        <th class="px-3 py-2 border-r border-outline">Cliente</th>
                        <th class="px-3 py-2 border-r border-outline text-right">Contratado</th>
                        <th class="px-3 py-2 border-r border-outline text-right">Cobrado</th>
                        <th class="px-3 py-2 border-r border-outline text-right">Músicos</th>
                        <th class="px-3 py-2 border-r border-outline text-right">Gastos</th>
                        <th class="px-3 py-2 border-r border-outline text-right">Balance bruto</th>
                        <th class="px-3 py-2 text-right">Resultado neto</th>
                    </x-slot:header>

                    @forelse ($balancesEventos as $be)
                        <tr class="border-b border-outline hover:bg-gold-500/5 transition-colors">
                            <td class="px-3 py-1.5 border-r border-outline whitespace-nowrap">
                                <span
                                    class="font-semibold text-gold-700 dark:text-gold-400">{{ $be['codigo_evento'] }}</span>
                                <div class="text-xs text-ink-secondary tabular-nums">
                                    {{ \Carbon\Carbon::parse($be['fecha_evento'])->format('d/m/Y') }}</div>
                            </td>
                            <td class="px-3 py-1.5 border-r border-outline max-w-xs truncate text-ink-primary"
                                title="{{ $be['cliente'] }}">{{ $be['cliente'] }}</td>
                            <td
                                class="px-3 py-1.5 border-r border-outline text-right whitespace-nowrap tabular-nums text-ink-primary">
                                Bs {{ number_format($be['monto_contratado'], 2) }}</td>
                            <td
                                class="px-3 py-1.5 border-r border-outline text-right whitespace-nowrap tabular-nums font-semibold text-emerald-700 dark:text-emerald-400">
                                Bs {{ number_format($be['total_cobrado'], 2) }}</td>
                            <td
                                class="px-3 py-1.5 border-r border-outline text-right whitespace-nowrap tabular-nums text-ink-primary">
                                Bs {{ number_format($be['total_asignado'], 2) }}</td>
                            <td
                                class="px-3 py-1.5 border-r border-outline text-right whitespace-nowrap tabular-nums text-amber-700 dark:text-amber-400">
                                Bs {{ number_format($be['gastos_evento'], 2) }}</td>
                            <td
                                class="px-3 py-1.5 border-r border-outline text-right whitespace-nowrap tabular-nums {{ $be['balance_bruto'] >= 0 ? 'text-ink-primary' : 'text-rose-700 dark:text-rose-400' }}">
                                Bs {{ number_format($be['balance_bruto'], 2) }}</td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums font-semibold {{ $be['balance_neto'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400' }}">
                                {{ $be['balance_neto'] >= 0 ? '+' : '-' }}Bs
                                {{ number_format(abs($be['balance_neto']), 2) }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-8 text-sm text-ink-secondary">No se encontraron
                                eventos en el período consultado.</td>
                        </tr>
                    @endforelse
                </x-ui.table>
            </div>

            <div class="md:hidden divide-y divide-outline">
                @forelse ($balancesEventos as $be)
                    <div class="px-4 py-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span
                                class="font-semibold text-sm text-gold-700 dark:text-gold-400">{{ $be['codigo_evento'] }}</span>
                            <span
                                class="text-sm tabular-nums font-semibold {{ $be['balance_neto'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400' }}">
                                {{ $be['balance_neto'] >= 0 ? '+' : '-' }}Bs
                                {{ number_format(abs($be['balance_neto']), 2) }}
                            </span>
                        </div>
                        <div class="text-sm text-ink-primary truncate">{{ $be['cliente'] }}</div>
                        <div class="text-xs text-ink-secondary">
                            {{ \Carbon\Carbon::parse($be['fecha_evento'])->format('d/m/Y') }} - Cobrado Bs
                            {{ number_format($be['total_cobrado'], 2) }} - Músicos Bs
                            {{ number_format($be['total_asignado'], 2) }} - Gastos Bs
                            {{ number_format($be['gastos_evento'], 2) }}
                        </div>
                    </div>
                @empty
                    <div class="text-center py-8 text-sm text-ink-secondary">No se encontraron eventos en el período
                        consultado.</div>
                @endforelse
            </div>

            {{-- ===================== GASTOS OPERATIVOS ===================== --}}
        @else
            <div class="grid grid-cols-1 lg:grid-cols-3">
                <div class="lg:border-r border-b lg:border-b-0 border-outline p-4 space-y-2">
                    <h2 class="text-sm font-semibold text-ink-primary">Resumen por categoría</h2>
                    @forelse ($gastosPorCategoria as $gpc)
                        <div class="flex items-center justify-between gap-3 text-sm">
                            <div class="min-w-0">
                                <div class="text-ink-primary truncate">{{ $gpc->categoria }}</div>
                                <div class="text-xs text-ink-secondary">{{ $gpc->cantidad }} registro(s)</div>
                            </div>
                            <span
                                class="tabular-nums font-semibold text-rose-700 dark:text-rose-400 whitespace-nowrap">Bs
                                {{ number_format($gpc->total, 2) }}</span>
                        </div>
                    @empty
                        <p class="text-sm text-ink-secondary">Sin gastos operativos registrados.</p>
                    @endforelse
                </div>

                <div class="lg:col-span-2 min-w-0">
                    <div class="px-4 py-2.5 border-b border-outline flex items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold text-ink-primary">Detalle de gastos operativos</h2>
                        <span class="text-sm text-ink-secondary">Total: <strong
                                class="tabular-nums text-rose-700 dark:text-rose-400">Bs
                                {{ number_format($gastosOperativos->sum('monto'), 2) }}</strong></span>
                    </div>

                    <div class="hidden md:block">
                        <x-ui.table>
                            <x-slot:header>
                                <th class="px-3 py-2 border-r border-outline">Fecha</th>
                                <th class="px-3 py-2 border-r border-outline">Categoría</th>
                                <th class="px-3 py-2 border-r border-outline">Concepto</th>
                                <th class="px-3 py-2 border-r border-outline">Proveedor</th>
                                <th class="px-3 py-2 text-right">Monto</th>
                            </x-slot:header>

                            @forelse ($gastosOperativos as $go)
                                <tr class="border-b border-outline hover:bg-gold-500/5 transition-colors">
                                    <td class="px-3 py-1.5 border-r border-outline whitespace-nowrap tabular-nums">
                                        {{ \Carbon\Carbon::parse($go->fecha)->format('d/m/Y') }}</td>
                                    <td
                                        class="px-3 py-1.5 border-r border-outline whitespace-nowrap text-gold-700 dark:text-gold-400">
                                        {{ $go->categoria }}</td>
                                    <td class="px-3 py-1.5 border-r border-outline text-ink-primary">
                                        {{ $go->concepto }}</td>
                                    <td class="px-3 py-1.5 border-r border-outline text-ink-secondary">
                                        {{ $go->proveedor ?: '-' }}</td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums font-semibold text-rose-700 dark:text-rose-400">
                                        Bs {{ number_format($go->monto, 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center py-8 text-sm text-ink-secondary">No se
                                        encontraron gastos operativos en este período.</td>
                                </tr>
                            @endforelse
                        </x-ui.table>
                    </div>

                    <div class="md:hidden divide-y divide-outline">
                        @forelse ($gastosOperativos as $go)
                            <div class="px-4 py-2.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span
                                        class="text-sm font-semibold text-ink-primary truncate">{{ $go->concepto }}</span>
                                    <span
                                        class="text-sm tabular-nums font-semibold text-rose-700 dark:text-rose-400 whitespace-nowrap">Bs
                                        {{ number_format($go->monto, 2) }}</span>
                                </div>
                                <div class="text-xs text-ink-secondary truncate">
                                    {{ \Carbon\Carbon::parse($go->fecha)->format('d/m/Y') }} - {{ $go->categoria }}
                                    @if ($go->proveedor)
                                        - {{ $go->proveedor }}
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="text-center py-8 text-sm text-ink-secondary">No se encontraron gastos
                                operativos en este período.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif

        @if ($cantidadFila !== null)
            <x-slot:footer>
                <span>{{ $cantidadFila }}
                    {{ $tipo_balance === 'por_evento' ? 'evento(s) evaluado(s)' : 'registro(s)' }}</span>
            </x-slot:footer>
        @endif
    </x-ui.panel>

    {{-- Caja actual: siempre la de hoy, no depende de los filtros de arriba --}}
    <x-ui.situacion-actual />
</div>