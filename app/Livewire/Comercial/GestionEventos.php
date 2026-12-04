<?php

namespace App\Livewire\Comercial;

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Url;
use App\Models\Evento;
use App\Models\Cliente;
use App\Models\Servicio;
use App\Models\Pago;
use App\Models\MovimientoFinanciero;
use App\Support\Caja;
use App\Models\Contrato;
use Illuminate\Support\Str;
use App\Models\MusicoPersonal;
use App\Models\EventoParticipante;
use App\Models\DistribucionEconomica;
use App\Traits\Auditable;
use App\Traits\ManejaFormularioEvento;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class GestionEventos extends Component
{
    use WithPagination, Auditable, ManejaFormularioEvento;

    public $search = '';

    #[Url(as: 'cliente_id')]
    public $cliente_filtro = '';

    public $estado_filtro = 'porrealizar'; // porrealizar | realizados | cancelados | '' (todos)

    // Rango de fechas del show (vacío = todas) y cantidad por página
    public $desde = '';
    public $hasta = '';
    public $por_pagina = 10;
    public $modalMapOpen = false;
    public $eventoMapa = null;

    // Propiedades para modal de Historial de Pagos
    public $modalHistorialPagosOpen = false;
    public $eventoHistorial = null;
    public $pagosHistorial = [];
    public $resumenFinanciero = [];

    // Modal de Cobro rápido (desde la lista de eventos)
    public $modalCobroOpen = false;
    public $cobro_evento_id = null;
    public $cobro_monto = '';
    public $cobro_metodo = 'EFECTIVO';
    public $cobro_obs = '';

    // Modal al cancelar un evento que ya tiene cobros: devolver todo, una parte o quedarse con el dinero
    public $modalCancelOpen = false;
    public $cancel_evento_id = null;
    public $cancel_cobrado = 0;
    public $cancel_modo = 'todo'; // todo | parte | quedarse
    public $cancel_monto = '';
    public $cancel_metodo = 'EFECTIVO';
    public $cancel_fecha = '';

    public function mount()
    {
        // Con "?cliente_id=" vacío no hay nada que decodificar
        if (request()->filled('cliente_id')) {
            $param = (string) request()->get('cliente_id');
            $decoded = \App\Services\Security\DocumentToken::decodeId($param, 'cliente');
            $this->cliente_filtro = $decoded ?: $param;
        }
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingClienteFiltro()
    {
        $this->resetPage();
    }

    public function updatingEstadoFiltro()
    {
        $this->resetPage();
    }

    public function updatingDesde()
    {
        $this->resetPage();
    }

    public function updatingHasta()
    {
        $this->resetPage();
    }

    public function updatingPorPagina()
    {
        $this->resetPage();
    }

    public function updatedPorPagina($v)
    {
        if (!in_array((int) $v, [10, 25, 50, 100, 200], true)) {
            $this->por_pagina = 10;
        }
    }

    public function rangoSemana()
    {
        $this->desde = now()->startOfWeek()->toDateString();
        $this->hasta = now()->endOfWeek()->toDateString();
        $this->resetPage();
    }

    public function limpiarRango()
    {
        $this->desde = '';
        $this->hasta = '';
        $this->resetPage();
    }

    // Mueve el rango hacia atrás (-1) o adelante (+1) tanto como dure; si está vacío, parte de la semana actual
    public function moverRango($dir)
    {
        if (!$this->desde || !$this->hasta) {
            $this->rangoSemana();
        }
        try {
            $d = \Carbon\Carbon::parse($this->desde)->startOfDay();
            $h = \Carbon\Carbon::parse($this->hasta)->startOfDay();
        } catch (\Throwable $e) {
            $this->rangoSemana();
            return;
        }
        if ($h->lt($d)) {
            [$d, $h] = [$h, $d];
        }
        $dias = $d->diffInDays($h) + 1;
        $this->desde = $d->copy()->addDays($dias * (int) $dir)->toDateString();
        $this->hasta = $h->copy()->addDays($dias * (int) $dir)->toDateString();
        $this->resetPage();
    }

    // Eventos Confirmados cuya fecha ya pasó (antes de hoy) y siguen sin marcarse como realizados
    private function pasadosSinMarcar()
    {
        return Evento::where('estado', 'Confirmado')->whereDate('fecha_evento', '<', now()->toDateString());
    }

    public function marcarPasadosRealizados()
    {
        $eventos = $this->pasadosSinMarcar()->get(['id', 'codigo_evento']);
        if ($eventos->isEmpty()) {
            return;
        }
        Evento::whereIn('id', $eventos->pluck('id'))->update(['estado' => 'Realizado']);
        $this->registrarAuditoria('Gestión Comercial', 'Marcar Realizados', 'Se marcaron como realizados ' . $eventos->count() . ' eventos pasados: ' . $eventos->pluck('codigo_evento')->implode(', '));
        session()->flash('success', $eventos->count() . ' eventos pasados marcados como realizados.');
    }

    public function verMapa($id)
    {
        $this->eventoMapa = Evento::with(['cliente', 'servicio'])->findOrFail($id);
        $this->modalMapOpen = true;
    }

    // Siempre abre el modal: sin cobros solo confirma; con cobros pregunta qué pasa con el dinero
    public function cancelarEvento($id)
    {
        $e = Evento::with('contrato')->findOrFail($id);
        if ($e->estado === 'Cancelado') {
            return;
        }

        // Un show que ya se hizo no se cancela (el servicio se dio): se marca como realizado
        $inicio = \Carbon\Carbon::parse($e->fecha_evento->format('Y-m-d') . ' ' . substr((string) ($e->hora_evento ?: '00:00'), 0, 5));
        if ($e->estado === 'Realizado' || $e->estado === 'Finalizado' || $inicio->lte(now())) {
            session()->flash('error', 'No se puede cancelar ' . $e->codigo_evento . ': el show ya se realizó (' . $inicio->format('d/m H:i') . '). Si no se hizo, edítelo o avise al administrador.');
            return;
        }

        $cobrado = $this->cobradoNeto($e);

        $this->cancel_evento_id = $e->id;
        $this->cancel_cobrado = $cobrado;
        $this->cancel_modo = 'quedarse';
        $this->cancel_monto = '';
        $this->cancel_metodo = $this->metodoUltimoCobro($e);
        $this->cancel_fecha = now()->toDateString();
        $this->resetValidation();
        $this->modalCancelOpen = true;
    }

    public function cerrarCancelar()
    {
        $this->modalCancelOpen = false;
        $this->cancel_evento_id = null;
        $this->resetValidation();
    }

    public function updatedCancelModo($v)
    {
        $this->cancel_monto = $v === 'todo' ? $this->cancel_cobrado : '';
    }

    public function confirmarCancelacion()
    {
        $e = Evento::with('contrato')->findOrFail($this->cancel_evento_id);
        if ($e->estado === 'Cancelado') {
            $this->cerrarCancelar();
            return;
        }

        $cobrado = $this->cobradoNeto($e);
        if ($cobrado <= 0.001) {
            $this->aplicarCancelacion($e, 0, 0, 'EFECTIVO', now()->toDateString());
            $this->cerrarCancelar();
            return;
        }

        $devolver = match ($this->cancel_modo) {
            'todo' => $cobrado,
            'parte' => (float) $this->cancel_monto,
            default => 0.0,
        };

        if ($this->cancel_modo === 'parte') {
            $this->validate([
                'cancel_monto' => 'required|numeric|gt:0|lt:' . $cobrado,
            ], [
                'cancel_monto.required' => 'Escriba cuánto se devuelve.',
                'cancel_monto.numeric' => 'El monto debe ser un número.',
                'cancel_monto.gt' => 'El monto debe ser mayor a cero.',
                'cancel_monto.lt' => 'Debe ser menos de lo cobrado (Bs ' . number_format($cobrado, 2) . '). Si devuelve todo, elija "Devolver todo".',
            ]);
        }
        $this->validate([
            'cancel_metodo' => 'required|in:EFECTIVO,QR',
            'cancel_fecha' => 'required|date|before_or_equal:today',
        ], [
            'cancel_fecha.required' => 'Indique la fecha de la devolución.',
            'cancel_fecha.before_or_equal' => 'La fecha no puede ser futura.',
        ]);

        $retenido = round($cobrado - $devolver, 2);
        DB::transaction(function () use ($e, $devolver, $retenido) {
            $this->aplicarCancelacion($e, $devolver, $retenido, $this->cancel_metodo, $this->cancel_fecha);
        });
        $this->cerrarCancelar();
    }

    // Cobros válidos del evento menos lo ya devuelto
    private function cobradoNeto(Evento $e): float
    {
        return Caja::pendienteDevolver($e);
    }

    private function metodoUltimoCobro(Evento $e): string
    {
        $ultimo = Pago::where('estado', 'Valido')
            ->where(fn($q) => $q->where('evento_id', $e->id)
                ->orWhere(fn($q2) => $e->contrato ? $q2->where('contrato_id', $e->contrato->id) : $q2->whereRaw('1 = 0')))
            ->latest('id')->first();

        return str_contains(strtoupper((string) ($ultimo->metodo_pago ?? '')), 'EFECTIVO') ? 'EFECTIVO' : 'QR';
    }

    // Cancela el evento y deja asentado qué pasó con el dinero cobrado (sin tocar los cobros ya registrados)
    private function aplicarCancelacion(Evento $e, float $devolver, float $retenido, string $metodo, string $fecha): void
    {
        $e->update(['estado' => 'Cancelado']);

        if ($devolver > 0.001) {
            MovimientoFinanciero::create([
                'tipo' => 'EGRESO',
                'clasificacion' => 'EVENTO',
                'categoria' => 'Devolución de cobro',
                'evento_id' => $e->id,
                'contrato_id' => $e->contrato->id ?? null,
                'concepto' => 'Devolución al cliente - ' . $e->codigo_evento,
                'monto' => $devolver,
                'metodo_pago' => $metodo,
                'fecha' => $fecha,
                'glosa' => $retenido > 0.001 ? 'Devolución parcial por evento cancelado' : 'Devolución por evento cancelado',
                'estado' => 'Valido',
                'user_id' => Auth::id(),
            ]);
        }

        if ($retenido > 0.001) {
            // Nota sin monto: deja constancia de lo que se quedó en caja y evita que figure como "por devolver"
            MovimientoFinanciero::create([
                'tipo' => 'EGRESO',
                'clasificacion' => 'EVENTO',
                'categoria' => 'Cobro retenido',
                'evento_id' => $e->id,
                'contrato_id' => $e->contrato->id ?? null,
                'concepto' => 'Se queda en caja Bs ' . number_format($retenido, 2) . ' - ' . $e->codigo_evento,
                'monto' => 0,
                'metodo_pago' => $metodo,
                'fecha' => $fecha,
                'glosa' => 'Adelanto retenido por evento cancelado',
                'estado' => 'Valido',
                'user_id' => Auth::id(),
            ]);
        }

        $detalle = $devolver > 0.001
            ? ' Devuelto Bs ' . number_format($devolver, 2) . ($retenido > 0.001 ? ', se queda Bs ' . number_format($retenido, 2) : '')
            : ($retenido > 0.001 ? ' Se queda en caja Bs ' . number_format($retenido, 2) : '');
        $this->registrarAuditoria('Gestión Comercial', 'Cancelar Evento', 'Se canceló el evento ' . $e->codigo_evento . '.' . $detalle);
        session()->flash('success', 'Evento ' . $e->codigo_evento . ' cancelado.' . $detalle);
    }

    public function devolverCobros($id)
    {
        $e = Evento::with('contrato')->findOrFail($id);
        if ($e->estado !== 'Cancelado') {
            return;
        }

        $monto = \App\Support\Caja::pendienteDevolver($e);
        if ($monto <= 0.001) {
            session()->flash('error', 'El evento ' . $e->codigo_evento . ' no tiene cobros por devolver.');
            return;
        }

        $ultimo = Pago::where('estado', 'Valido')
            ->where(fn($q) => $q->where('evento_id', $e->id)
                ->orWhere(fn($q2) => $e->contrato ? $q2->where('contrato_id', $e->contrato->id) : $q2->whereRaw('1 = 0')))
            ->latest('id')->first();
        $metodo = str_contains(strtoupper((string) ($ultimo->metodo_pago ?? '')), 'EFECTIVO') ? 'EFECTIVO' : 'QR';

        \App\Models\MovimientoFinanciero::create([
            'tipo' => 'EGRESO',
            'clasificacion' => 'EVENTO',
            'categoria' => 'Devolución de cobro',
            'evento_id' => $e->id,
            'contrato_id' => $e->contrato->id ?? null,
            'concepto' => 'Devolución al cliente - ' . $e->codigo_evento,
            'monto' => $monto,
            'metodo_pago' => $metodo,
            'fecha' => now()->toDateString(),
            'glosa' => 'Devolución por evento cancelado',
            'estado' => 'Valido',
            'user_id' => Auth::id(),
        ]);

        $this->registrarAuditoria('Gestión Comercial', 'Devolver Cobro', 'Se devolvió Bs ' . number_format($monto, 2) . ' del evento cancelado ' . $e->codigo_evento);
        session()->flash('success', 'Devolución de Bs ' . number_format($monto, 2) . ' registrada como egreso de caja (' . $metodo . ').');
    }

    public function reactivarEvento($id)
    {
        $e = Evento::with('contrato')->findOrFail($id);
        if ($e->estado !== 'Cancelado') {
            return;
        }

        if (Caja::tieneDevolucion($e)) {
            session()->flash('error', 'No se puede reactivar ' . $e->codigo_evento . ': ya se devolvió dinero al cliente. Cree un evento nuevo.');
            return;
        }

        $cruces = $this->eventosQueSeCruzan($e->fecha_evento->format('Y-m-d'), $e->hora_evento, $e->duracion_horas, $e->id);
        if (!empty($cruces)) {
            session()->flash('error', 'No se puede reactivar: el horario se cruza con ' . implode('; ', $cruces) . '.');
            return;
        }

        $nuevo = $e->contrato
            ? ((float) $e->contrato->total_pagado > 0 ? 'Confirmado' : 'Reservado')
            : 'Reservado';
        $e->update(['estado' => $nuevo]);
        $this->registrarAuditoria('Gestión Comercial', 'Reactivar Evento', 'Se reactivó el evento ' . $e->codigo_evento . ' como ' . $nuevo);
        session()->flash('success', 'Evento ' . $e->codigo_evento . ' reactivado como ' . $nuevo . '.');
    }

    // Eliminar solo si no tiene ningún cobro ni pago a personal (si no, usar Cancelar)
    public function eliminarEvento($id)
    {
        $e = Evento::with('contrato')->findOrFail($id);

        $tieneCobros = Pago::where('evento_id', $e->id)
            ->orWhere(fn($q) => $e->contrato ? $q->where('contrato_id', $e->contrato->id) : $q->whereRaw('1 = 0'))
            ->exists();
        if ($tieneCobros) {
            session()->flash('error', 'No se puede eliminar ' . $e->codigo_evento . ': tiene cobros registrados. Use "Cancelar evento".');
            return;
        }

        $tienePagosPersonal = EventoParticipante::with('pagosValidos')->where('evento_id', $e->id)->get()
            ->contains(fn($ep) => $ep->pagosValidos->sum('monto') > 0);
        if ($tienePagosPersonal) {
            session()->flash('error', 'No se puede eliminar ' . $e->codigo_evento . ': ya se pagó a personal. Use "Cancelar evento".');
            return;
        }

        try {
            DB::transaction(function () use ($e) {
                DistribucionEconomica::where('evento_id', $e->id)->delete();
                EventoParticipante::where('evento_id', $e->id)->delete();
                if ($e->contrato) {
                    $e->contrato->delete();
                }
                $e->delete();
            });
        } catch (\Throwable $ex) {
            \Illuminate\Support\Facades\Log::error('Error al eliminar evento: ' . $ex->getMessage());
            session()->flash('error', 'No se pudo eliminar ' . $e->codigo_evento . ' porque tiene datos relacionados. Use "Cancelar evento".');
            return;
        }

        $this->registrarAuditoria('Gestión Comercial', 'Eliminar Evento', 'Se eliminó el evento ' . $e->codigo_evento);
        session()->flash('success', 'Evento ' . $e->codigo_evento . ' eliminado.');
    }

    public function abrirCobro($id)
    {
        $e = Evento::with('contrato')->findOrFail($id);

        if (!$e->contrato) {
            session()->flash('error', 'Este evento no tiene contrato. Créalo primero en Contratos.');
            return;
        }
        if ($e->estado === 'Cancelado') {
            session()->flash('error', 'El evento está cancelado: no se pueden registrar cobros.');
            return;
        }
        $saldo = (float) $e->contrato->saldo_pendiente;
        if ($saldo <= 0.001) {
            session()->flash('error', 'El contrato de ' . $e->codigo_evento . ' ya está pagado por completo.');
            return;
        }

        $this->resetValidation();
        $this->cobro_evento_id = $e->id;
        $this->cobro_monto = round($saldo, 2);
        $this->cobro_metodo = 'EFECTIVO';
        $this->cobro_obs = '';
        $this->modalCobroOpen = true;
    }

    public function cerrarCobro()
    {
        $this->modalCobroOpen = false;
        $this->cobro_evento_id = null;
        $this->resetValidation();
    }

    public function guardarCobro()
    {
        $this->validate([
            'cobro_monto' => 'required|numeric|gt:0',
            'cobro_metodo' => 'required|in:EFECTIVO,QR',
            'cobro_obs' => 'nullable|string|max:255',
        ], [
            'cobro_monto.required' => 'Ingrese el monto a cobrar.',
            'cobro_monto.numeric' => 'El monto debe ser un número.',
            'cobro_monto.gt' => 'El monto debe ser mayor a cero.',
        ]);

        $e = Evento::with('contrato')->findOrFail($this->cobro_evento_id);
        if (!$e->contrato) {
            $this->cerrarCobro();
            return;
        }

        $codigo = null;
        DB::transaction(function () use ($e, &$codigo) {
            $contrato = Contrato::lockForUpdate()->findOrFail($e->contrato->id);
            $montoPago = round((float) $this->cobro_monto, 2);

            if ($montoPago > (float) $contrato->saldo_pendiente + 0.001) {
                $this->addError('cobro_monto', 'El monto (Bs ' . number_format($montoPago, 2) . ') es mayor al saldo pendiente (Bs ' . number_format($contrato->saldo_pendiente, 2) . ').');
                return;
            }

            $pago = Pago::create([
                'numero_recibo' => $this->siguienteNumero('pagos', 'numero_recibo', 'REC-'),
                'contrato_id' => $contrato->id,
                'cliente_id' => $contrato->cliente_id,
                'evento_id' => $contrato->evento_id,
                'fecha_pago' => date('Y-m-d H:i:s'),
                'monto' => $montoPago,
                'metodo_pago' => $this->cobro_metodo,
                'observaciones' => trim((string) $this->cobro_obs),
                'codigo_verificacion' => Str::random(40),
                'estado' => 'Valido',
                'user_id' => Auth::id(),
            ]);

            $nuevoTotalPagado = (float) $contrato->total_pagado + $montoPago;
            $nuevoSaldo = max(0, (float) $contrato->monto_total - $nuevoTotalPagado);
            $nuevoEstado = in_array($contrato->estado, ['Borrador', 'Pendiente de Confirmacion'])
                ? 'Confirmado'
                : $contrato->estado;

            $contrato->update([
                'total_pagado' => $nuevoTotalPagado,
                'saldo_pendiente' => $nuevoSaldo,
                'estado' => $nuevoEstado,
            ]);

            if (in_array($e->estado, ['Pendiente', 'Reservado'])) {
                $e->update(['estado' => 'Confirmado']);
            }

            $this->registrarAuditoria('Gestión Comercial', 'Registrar Pago Cliente', 'Cobro rápido desde Eventos: recibo ' . $pago->numero_recibo . ' por Bs ' . number_format($montoPago, 2) . ' del evento ' . $e->codigo_evento);

            $codigo = $pago->codigo_verificacion;
        });

        if (!$codigo) {
            return;
        }

        $this->cerrarCobro();
        // Se queda en el listado; el recibo se abre solo si lo pides desde el aviso
        session()->flash('success', 'Cobro registrado en ' . $e->codigo_evento . '.');
        session()->flash('recibo_codigo', $codigo);
    }

    public function abrirHistorialPagos($id)
    {
        $this->eventoHistorial = Evento::with(['cliente', 'servicio', 'contrato'])->findOrFail($id);

        $contrato = $this->eventoHistorial->contrato;
        $montoTotal = $contrato ? (float)$contrato->monto_total : 0;

        $pagos = Pago::where(function ($q) use ($id, $contrato) {
            $q->where('evento_id', $id);
            if ($contrato) {
                $q->orWhere('contrato_id', $contrato->id);
            }
        })
            ->with('user')
            ->orderBy('fecha_pago', 'asc')
            ->get();

        $totalAbonado = (float)$pagos->where('estado', 'Valido')->sum('monto');
        $saldoPendiente = max(0, $montoTotal - $totalAbonado);

        $this->pagosHistorial = $pagos;
        $this->resumenFinanciero = [
            'monto_total' => $montoTotal,
            'total_abonado' => $totalAbonado,
            'saldo_pendiente' => $saldoPendiente,
            'tiene_contrato' => !empty($contrato),
            'numero_contrato' => $contrato?->numero_contrato,
            'estado_contrato' => $contrato?->estado,
            'contrato_id' => $contrato?->id,
        ];

        $this->registrarAuditoria(
            'Gestión Comercial',
            'Consultar Historial de Pagos Evento',
            "Se consultó el historial de pagos del evento {$this->eventoHistorial->codigo_evento} (Cliente: " . ($this->eventoHistorial->cliente->nombre_completo ?? 'N/A') . ")"
        );

        $this->modalHistorialPagosOpen = true;
    }

    public function cerrarHistorialPagos()
    {
        $this->modalHistorialPagosOpen = false;
        $this->eventoHistorial = null;
        $this->pagosHistorial = [];
        $this->resumenFinanciero = [];
    }

    private const GRUPOS_ESTADO = [
        'porrealizar' => ['Pendiente', 'Cotizado', 'Reservado', 'Confirmado'],
        'realizados' => ['Realizado', 'Finalizado'],
        'cancelados' => ['Cancelado'],
    ];

    private function filtroEstado($q)
    {
        if (isset(self::GRUPOS_ESTADO[$this->estado_filtro])) {
            $q->whereIn('estado', self::GRUPOS_ESTADO[$this->estado_filtro]);
        } elseif ($this->estado_filtro) {
            $q->where('estado', $this->estado_filtro);
        }
        return $q;
    }

    // Marcar el show como realizado (el cliente ya lo recibió)
    public function marcarRealizado($id)
    {
        $e = Evento::findOrFail($id);
        if (in_array($e->estado, ['Cancelado', 'Realizado', 'Finalizado'])) {
            return;
        }
        $e->update(['estado' => 'Realizado']);
        $this->registrarAuditoria('Gestión Comercial', 'Marcar Realizado', 'Se marcó como realizado el evento ' . $e->codigo_evento);
        session()->flash('success', 'Evento ' . $e->codigo_evento . ' marcado como realizado.');
    }

    private function eventosQuery()
    {
        return Evento::query()
            ->when($this->search, function ($q) {
                $q->where(function ($qq) {
                    $qq->where('codigo_evento', 'like', '%' . $this->search . '%')
                        ->orWhere('contacto_evento', 'like', '%' . $this->search . '%')
                        ->orWhere('direccion_evento', 'like', '%' . $this->search . '%')
                        ->orWhereHas('cliente', function ($c) {
                            $c->where('nombre_completo', 'like', '%' . $this->search . '%');
                        })
                        ->orWhereHas('servicio', function ($s) {
                            $s->where('nombre', 'like', '%' . $this->search . '%');
                        });
                });
            })
            ->when($this->cliente_filtro, fn($q) => $q->where('cliente_id', $this->cliente_filtro))
            ->when($this->desde, fn($q) => $q->whereDate('fecha_evento', '>=', $this->desde))
            ->when($this->hasta, fn($q) => $q->whereDate('fecha_evento', '<=', $this->hasta));
    }

    public function render()
    {
        $eventos = $this->eventosQuery()
            ->with(['cliente', 'servicio', 'user', 'contrato.pagos', 'pagos', 'participantes.persona'])
            ->tap(fn($q) => $this->filtroEstado($q))
            ->when(
                in_array($this->estado_filtro, ['porrealizar', ''], true),
                // Primero lo que viene (el más cercano arriba) y después lo que ya pasó (el más reciente primero)
                fn($q) => $q->orderByRaw('(fecha_evento < ?) asc', [now()->toDateString()])
                    ->orderByRaw('ABS(DATEDIFF(fecha_evento, ?)) asc', [now()->toDateString()]),
                fn($q) => $q->orderBy('fecha_evento', 'desc')
            )
            ->orderBy('hora_evento', 'asc')
            ->paginate((int) $this->por_pagina);

        $estados = $this->eventosQuery()
            ->selectRaw('estado, count(*) as total')
            ->groupBy('estado')
            ->orderBy('estado')
            ->pluck('total', 'estado');

        $conteos = [];
        foreach (self::GRUPOS_ESTADO as $clave => $lista) {
            $conteos[$clave] = (int) collect($estados)->only($lista)->sum();
        }

        // Totales de TODOS los eventos del filtro (no solo de la página). El saldo no cuenta los cancelados.
        $idsFiltro = $this->eventosQuery()
            ->tap(fn($q) => $this->filtroEstado($q))
            ->select('eventos.id');
        $idsActivos = $this->eventosQuery()
            ->tap(fn($q) => $this->filtroEstado($q))
            ->where('estado', '!=', 'Cancelado')
            ->select('eventos.id');
        $sumas = Contrato::whereIn('evento_id', $idsFiltro)
            ->selectRaw('COALESCE(SUM(monto_total),0) as contratado, COALESCE(SUM(total_pagado),0) as abonado')
            ->first();
        $totales = [
            'contratado' => (float) ($sumas->contratado ?? 0),
            'abonado' => (float) ($sumas->abonado ?? 0),
            'saldo' => (float) Contrato::whereIn('evento_id', $idsActivos)->sum('saldo_pendiente'),
        ];

        $clientes = Cliente::where('estado', 'Activo')->orderBy('nombre_completo', 'asc')->get();
        return view('livewire.comercial.gestion-eventos', [
            'totales' => $totales,
            'conteos' => $conteos,
            'eventos' => $eventos,
            'totalEventos' => $this->eventosQuery()->count(),
            'pasadosSinMarcar' => $this->pasadosSinMarcar()->count(),
            'estados' => $estados,
            'clientes' => $clientes,
            'eventoCobro' => ($this->modalCobroOpen && $this->cobro_evento_id)
                ? Evento::with(['cliente', 'contrato'])->find($this->cobro_evento_id)
                : null,
        ] + $this->datosFormularioEvento())->layout('components.layouts.app', [
            'title' => 'Gestión de Eventos - Mariachi León Guanajuato',
            'themed' => true,
        ]);
    }
}