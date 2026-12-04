<?php

namespace App\Support;

use App\Models\FondoComunMovimiento;
use App\Models\MovimientoFinanciero;
use App\Models\MusicoPersonal;
use App\Models\Pago;
use App\Models\PagoParticipante;
use Illuminate\Support\Facades\DB;

/**
 * Cifras de caja compartidas por Cobros, Pagos a personal e Ingresos/Egresos.
 */
class Caja
{
    /** El acumulado cuenta eventos desde esta fecha (antes de esto el minibús se pagaba como personal). */
    public const MINIBUS_DESDE = '2000-01-01';
    /** Categoría con la que se registran los gastos del minibús en Ingresos / Egresos. */
    public const MINIBUS_CATEGORIA = 'Minibús (gasolina / mantenimiento)';
    /** Categoría con la que se registran los gastos del sonido (equipos / mantenimiento). */
    public const SONIDO_CATEGORIA = 'Sonido (equipos / mantenimiento)';
    /** Tipos de personal que manejan una cuenta aparte (fondo propio) y no cuentan como deuda. */
    public const TIPOS_FONDO = ['Transporte', 'Sonido'];

    /** Los pagos cargados de golpe el 01/12/2026 (datos antiguos) no cuentan como movimiento "del mes". */
    public const CARGA_INICIAL_DESDE = '2026-12-01 00:00:00';
    public const CARGA_INICIAL_HASTA = '2026-12-01 02:00:00';
    /** Los pagos de esa carga se informan en noviembre (sus shows eran de noviembre). No se modifica ningún dato guardado. */
    public const CARGA_INICIAL_FECHA_REAL = '2026-11-30 23:59:00';

    /** Segunda carga de datos atrasados (shows de noviembre registrados la noche del 03/12/2026). */
    public const CARGA_2_DESDE = '2026-12-03 21:00:00';
    public const CARGA_2_HASTA = '2026-12-03 22:30:00';

    /** Fecha con la que un pago cuenta en los informes por mes (SQL). Solo cambia la de las cargas atrasadas del 01/12 y del 03/12. */
    public static function fechaPagoSql(string $col = 'fecha_pago'): string
    {
        return "(CASE WHEN ({$col} >= '" . self::CARGA_INICIAL_DESDE . "' AND {$col} < '" . self::CARGA_INICIAL_HASTA . "')"
            . " OR ({$col} >= '" . self::CARGA_2_DESDE . "' AND {$col} < '" . self::CARGA_2_HASTA . "')"
            . " THEN '" . self::CARGA_INICIAL_FECHA_REAL . "' ELSE {$col} END)";
    }

    /** Ingresos y egresos del mes en curso (la carga inicial del 01/12 se informa en noviembre; sin el minibús, que va aparte). */
    public static function mes(): array
    {
        $ini = now()->startOfMonth();
        $fin = now()->endOfMonth();
        $desdeP = $ini->toDateString() . ' 00:00:00';
        $hastaP = $fin->toDateString() . ' 23:59:59';

        $cobros = (float) Pago::where('estado', 'Valido')->whereRaw(self::fechaPagoSql() . ' BETWEEN ? AND ?', [$desdeP, $hastaP])->sum('monto');
        $extra = (float) MovimientoFinanciero::valido()->where('tipo', 'INGRESO')
            ->whereBetween('fecha', [$ini->toDateString(), $fin->toDateString()])->sum('monto');
        $personal = (float) PagoParticipante::where('estado', 'Valido')->whereRaw(self::fechaPagoSql() . ' BETWEEN ? AND ?', [$desdeP, $hastaP])
            ->sum(DB::raw('monto - COALESCE(aporte_fondo, 0)'));
        $gastos = (float) MovimientoFinanciero::valido()->egresos()
            ->where(fn($q) => $q->whereNull('categoria')->orWhereNotIn('categoria', [self::MINIBUS_CATEGORIA, self::SONIDO_CATEGORIA]))
            ->whereBetween('fecha', [$ini->toDateString(), $fin->toDateString()])->sum('monto');

        // Por método (todo lo que no es efectivo cuenta como QR/banco)
        $porMetodo = function ($query, $col, $expr = 'monto') {
            $r = ['Efectivo' => 0.0, 'QR' => 0.0];
            foreach ($query->selectRaw("UPPER($col) as m, SUM($expr) as t")->groupByRaw("UPPER($col)")->get() as $x) {
                $r[str_contains((string) $x->m, 'EFECTIVO') ? 'Efectivo' : 'QR'] += (float) $x->t;
            }
            return $r;
        };
        $iCobros = $porMetodo(Pago::where('estado', 'Valido')->whereRaw(self::fechaPagoSql() . ' BETWEEN ? AND ?', [$desdeP, $hastaP]), 'metodo_pago');
        $iExtra = $porMetodo(MovimientoFinanciero::valido()->where('tipo', 'INGRESO')
            ->whereBetween('fecha', [$ini->toDateString(), $fin->toDateString()]), 'metodo_pago');
        $ePers = $porMetodo(PagoParticipante::where('estado', 'Valido')->whereRaw(self::fechaPagoSql() . ' BETWEEN ? AND ?', [$desdeP, $hastaP]), 'metodo_pago', 'monto - COALESCE(aporte_fondo, 0)');
        $eGas = $porMetodo(MovimientoFinanciero::valido()->egresos()
            ->where(fn($q) => $q->whereNull('categoria')->orWhereNotIn('categoria', [self::MINIBUS_CATEGORIA, self::SONIDO_CATEGORIA]))
            ->whereBetween('fecha', [$ini->toDateString(), $fin->toDateString()]), 'metodo_pago');

        return [
            'ini' => $ini->toDateString(),
            'fin' => $fin->toDateString(),
            'cobros' => $cobros,
            'extra' => $extra,
            'ingresos' => $cobros + $extra,
            'personal' => $personal,
            'gastos' => $gastos,
            'egresos' => $personal + $gastos,
            'ing_efe' => $iCobros['Efectivo'] + $iExtra['Efectivo'],
            'ing_qr' => $iCobros['QR'] + $iExtra['QR'],
            'egr_efe' => $ePers['Efectivo'] + $eGas['Efectivo'],
            'egr_qr' => $ePers['QR'] + $eGas['QR'],
        ];
    }

    /** Solo shows que ya ocurrieron: su fecha y hora de inicio ya pasaron (no basta con que sea hoy). */
    public static function soloOcurridos($query, string $e = 'e')
    {
        return $query->whereRaw(
            "TIMESTAMP({$e}.fecha_evento, COALESCE({$e}.hora_evento, '00:00:00')) <= ?",
            [now()->toDateTimeString()]
        );
    }

    /**
     * Condición SQL: excluye lo asignado a Transporte (minibús) y Sonido en eventos desde MINIBUS_DESDE.
     * Eso no se le debe a nadie: va a su fondo (Minibús o Sonido). Sirve para consultas con o sin alias.
     */
    public static function sinFondoMinibus($query, string $ep = 'ep')
    {
        return $query->whereRaw(
            "NOT EXISTS (SELECT 1 FROM musicos_personal mp JOIN eventos ev ON ev.id = {$ep}.evento_id "
                . "WHERE mp.id = {$ep}.persona_id AND mp.tipo IN ('Transporte', 'Sonido') AND ev.fecha_evento >= ?)",
            [self::MINIBUS_DESDE]
        );
    }

    /**
     * Fondo Minibús: lo asignado al Minibus en eventos ya realizados (no cancelados), desde que empezó el sistema,
     * cuyo contrato el cliente ya pagó completo, menos los gastos del minibús y lo que ya se le entregó como pago.
     * 'pendiente' = lo que entrará al fondo cuando esos clientes terminen de pagar.
     * No mueve la caja: aparta dinero que ya está en caja.
     */
    public static function minibus(?string $desde = null, ?string $hasta = null): array
    {
        return self::fondo('Transporte', self::MINIBUS_CATEGORIA, '%mini%', $desde, $hasta);
    }

    /** Fondo Sonido: igual que el minibús, para el personal tipo Sonido. Sus gastos son solo los de su categoría. */
    public static function sonido(?string $desde = null, ?string $hasta = null): array
    {
        return self::fondo('Sonido', self::SONIDO_CATEGORIA, null, $desde, $hasta);
    }

    /** Últimos gastos de un fondo ('minibus' o 'sonido'): los mismos que se restan en su saldo. */
    public static function gastosFondo(string $clave, int $limite = 8)
    {
        $esMini = $clave === 'minibus';
        $categoria = $esMini ? self::MINIBUS_CATEGORIA : self::SONIDO_CATEGORIA;

        return MovimientoFinanciero::valido()->egresos()
            ->where(fn($q) => $esMini
                ? $q->where('categoria', $categoria)->orWhere('concepto', 'like', '%mini%')
                : $q->where('categoria', $categoria))
            ->orderByDesc('fecha')->orderByDesc('id')->limit($limite)->get();
    }

    /** Cálculo común de un fondo aparte (minibús, sonido) según el tipo de personal. */
    private static function fondo(string $tipo, string $categoria, ?string $conceptoLike, ?string $desde, ?string $hasta): array
    {
        $base = fn() => DB::table('evento_participantes as ep')
            ->join('eventos as e', 'e.id', '=', 'ep.evento_id')
            ->join('musicos_personal as mp', 'mp.id', '=', 'ep.persona_id')
            ->leftJoin('contratos as c', function ($j) {
                $j->on('c.evento_id', '=', 'e.id')->whereNull('c.deleted_at');
            })
            ->where('mp.tipo', $tipo)
            ->where('e.estado', '!=', 'Cancelado')
            ->whereDate('e.fecha_evento', '>=', self::MINIBUS_DESDE)
            ->when($desde, fn($q) => $q->whereDate('e.fecha_evento', '>=', $desde))
            ->when($hasta, fn($q) => $q->whereDate('e.fecha_evento', '<=', $hasta))
            ->tap(fn($q) => self::soloOcurridos($q));

        $pagado = $base()
            ->where(fn($q) => $q->whereNull('c.id')->orWhere('c.saldo_pendiente', '<=', 0))
            ->selectRaw('COALESCE(SUM(ep.monto_asignado),0) as total, COUNT(DISTINCT ep.evento_id) as eventos')
            ->first();

        $pendiente = (float) $base()
            ->where('c.saldo_pendiente', '>', 0)
            ->sum('ep.monto_asignado');

        $acumulado = (float) ($pagado->total ?? 0);
        // Gastos del minibús: los registrados con su categoría y los antiguos que dicen "mini" en el concepto
        $gastado = (float) MovimientoFinanciero::valido()->egresos()
            ->where(fn($q) => $conceptoLike
                ? $q->where('categoria', $categoria)->orWhere('concepto', 'like', $conceptoLike)
                : $q->where('categoria', $categoria))
            ->when($desde, fn($q) => $q->whereDate('fecha', '>=', $desde))
            ->when($hasta, fn($q) => $q->whereDate('fecha', '<=', $hasta))
            ->sum('monto');

        // Lo que ya se le entregó al minibús como pago de personal (ya salió de caja)
        $entregado = (float) DB::table('pagos_participantes as pp')
            ->leftJoin('evento_participantes as ep', 'ep.id', '=', 'pp.evento_participante_id')
            ->join('musicos_personal as mp', 'mp.id', '=', DB::raw('COALESCE(pp.persona_id, ep.persona_id)'))
            ->where('pp.estado', 'Valido')
            ->where('mp.tipo', $tipo)
            ->when($desde, fn($q) => $q->whereRaw(self::fechaPagoSql('pp.fecha_pago') . ' >= ?', [$desde . ' 00:00:00']))
            ->when($hasta, fn($q) => $q->whereRaw(self::fechaPagoSql('pp.fecha_pago') . ' <= ?', [$hasta . ' 23:59:59']))
            ->sum(DB::raw('pp.monto - COALESCE(pp.aporte_fondo, 0)'));

        return [
            'eventos' => (int) ($pagado->eventos ?? 0),
            'acumulado' => $acumulado,
            'pendiente' => $pendiente,
            'gastado' => $gastado,
            'entregado' => $entregado,
            'saldo' => round($acumulado - $gastado - $entregado, 2),
            // Lo que la persona tiene en su poder: lo que ya recibió menos lo gastado (solo para mostrar; no mueve la caja)
            'en_mano' => round($entregado - $gastado, 2),
        ];
    }

    /** El evento ya tuvo una devolución de dinero al cliente (no se puede reactivar sin descuadrar la caja). */
    public static function tieneDevolucion(\App\Models\Evento $e): bool
    {
        return MovimientoFinanciero::valido()->egresos()
            ->where('categoria', 'Devolución de cobro')->where('evento_id', $e->id)->exists();
    }

    /** Cobros válidos de un evento cancelado menos lo ya devuelto al cliente. */
    public static function pendienteDevolver(\App\Models\Evento $e): float
    {
        // Si al cancelar se decidió que el dinero se queda en caja, ya no hay nada por devolver
        if (MovimientoFinanciero::valido()->where('categoria', 'Cobro retenido')->where('evento_id', $e->id)->exists()) {
            return 0.0;
        }
        $contratoId = $e->contrato->id ?? null;
        $cobrado = (float) Pago::where('estado', 'Valido')
            ->where(fn($q) => $q->where('evento_id', $e->id)
                ->orWhere(fn($q2) => $contratoId ? $q2->where('contrato_id', $contratoId) : $q2->whereRaw('1 = 0')))
            ->sum('monto');
        $devuelto = (float) MovimientoFinanciero::valido()->egresos()
            ->where('categoria', 'Devolución de cobro')->where('evento_id', $e->id)->sum('monto');

        return round($cobrado - $devuelto, 2);
    }

    /** Lo que realmente se puede gastar: caja (ya sin fondo común) menos lo apartado para el minibús y el sonido. */
    public static function disponible(): array
    {
        $caja = self::saldos();
        $total = (float) array_sum($caja);
        $reservado = max(0.0, (float) self::minibus()['saldo']);
        $reservadoSonido = max(0.0, (float) self::sonido()['saldo']);

        return [
            'caja' => $total,
            'efectivo' => (float) $caja['Efectivo'],
            'qr' => (float) $caja['QR'],
            'minibus' => $reservado,
            'sonido' => $reservadoSonido,
            'disponible' => round($total - $reservado - $reservadoSonido, 2),
        ];
    }

    /** Gastos del minibús/sonido: salen de la plata que ya se les entregó, no de la caja. */
    private static function sinGastosDeFondos($q)
    {
        return $q->where(fn($w) => $w->whereNull('categoria')->orWhereNotIn('categoria', [self::MINIBUS_CATEGORIA, self::SONIDO_CATEGORIA]))
            ->where(fn($w) => $w->whereNull('concepto')->orWhere('concepto', 'not like', '%mini%'));
    }

    /** Caja por método: cobros + ingresos extra - gastos - pagos a personal - aportes al fondo + retiros del fondo. */
    public static function saldos(): array
    {
        // Todo lo que no es efectivo (QR, transferencia, tarjeta) cuenta como QR/banco.
        $norm = fn($m) => str_contains(strtoupper((string) $m), 'EFECTIVO') ? 'Efectivo' : 'QR';
        $caja = ['Efectivo' => 0.0, 'QR' => 0.0];

        $sumar = function ($query, $col, $signo, $expr = 'monto') use (&$caja, $norm) {
            foreach ($query->selectRaw("UPPER($col) as m, SUM($expr) as t")->groupByRaw("UPPER($col)")->get() as $r) {
                $caja[$norm($r->m)] += $signo * (float) $r->t;
            }
        };

        $sumar(Pago::where('estado', 'Valido'), 'metodo_pago', 1);
        $sumar(MovimientoFinanciero::where('estado', 'Valido')->where('tipo', 'INGRESO'), 'metodo_pago', 1);
        $sumar(self::sinGastosDeFondos(MovimientoFinanciero::where('estado', 'Valido')->where('tipo', 'EGRESO')), 'metodo_pago', -1);
        // Al personal solo sale lo que recibe en mano; lo que deja en el fondo se resta con el aporte.
        $sumar(PagoParticipante::where('estado', 'Valido'), 'metodo_pago', -1, 'monto - COALESCE(aporte_fondo, 0)');
        $sumar(FondoComunMovimiento::where('estado', 'Valido')->where('tipo', 'INGRESO'), 'metodo', -1);
        $sumar(FondoComunMovimiento::where('estado', 'Valido')->where('tipo', 'EGRESO'), 'metodo', 1);

        return $caja;
    }

    /** De dónde sale la caja, en simple: cuánto entró, cuánto salió y cuánto se apartó (suma = saldos()). */
    public static function desglose(): array
    {
        $cobros = (float) Pago::where('estado', 'Valido')->sum('monto');
        $extra = (float) MovimientoFinanciero::where('estado', 'Valido')->where('tipo', 'INGRESO')->sum('monto');
        $gastos = (float) self::sinGastosDeFondos(MovimientoFinanciero::where('estado', 'Valido')->where('tipo', 'EGRESO'))->sum('monto');
        $personal = (float) PagoParticipante::where('estado', 'Valido')->sum(DB::raw('monto - COALESCE(aporte_fondo, 0)'));
        $fondoIn = (float) FondoComunMovimiento::where('estado', 'Valido')->where('tipo', 'INGRESO')->sum('monto');
        $fondoOut = (float) FondoComunMovimiento::where('estado', 'Valido')->where('tipo', 'EGRESO')->sum('monto');

        return [
            'cobros' => $cobros,
            'extra' => $extra,
            'gastos' => $gastos,
            'personal' => $personal,
            'fondo' => $fondoIn - $fondoOut,
        ];
    }

    /** Saldo del fondo común por método (aportes - retiros). */
    public static function fondoPorMetodo(): array
    {
        $fondo = ['Efectivo' => 0.0, 'QR' => 0.0];
        $rows = FondoComunMovimiento::where('estado', 'Valido')
            ->selectRaw('UPPER(metodo) as m, tipo, SUM(monto) as t')
            ->groupByRaw('UPPER(metodo), tipo')->get();
        foreach ($rows as $r) {
            $k = str_contains((string) $r->m, 'EFECTIVO') ? 'Efectivo' : 'QR';
            $fondo[$k] += ($r->tipo === 'INGRESO' ? 1 : -1) * (float) $r->t;
        }
        return $fondo;
    }

    /**
     * Lo que se le debe al personal, separado en:
     *  - realizada: shows que ya pasaron (o sueldos del mes) y no se pagaron -> hay que pagarlo
     *  - futura: shows que aún no se hacen (comprometido, todavía no se debe)
     * realizada + futura = deudaPersonal().
     */
    public static function deudaPersonalDesglose(): array
    {
        $hoy = now()->toDateString();
        $asignado = function ($soloPasados) use ($hoy) {
            return DB::table('evento_participantes as ep')
                ->join('eventos as e', 'e.id', '=', 'ep.evento_id')
                ->where('e.estado', '!=', 'Cancelado')
                ->when($soloPasados, fn($q) => self::soloOcurridos($q))
                ->tap(fn($q) => self::sinFondoMinibus($q))
                ->selectRaw('ep.persona_id as pid, SUM(ep.monto_asignado) as total')
                ->groupBy('ep.persona_id')->pluck('total', 'pid');
        };
        $asigTotal = $asignado(false);
        $asigPasado = $asignado(true);

        $pagado = function ($desde = null) {
            return DB::table('pagos_participantes as pp')
                ->leftJoin('evento_participantes as ep', 'ep.id', '=', 'pp.evento_participante_id')
                ->where('pp.estado', 'Valido')
                ->when($desde, fn($q) => $q->where('pp.fecha_pago', '>=', $desde->toDateTimeString()))
                ->selectRaw('COALESCE(pp.persona_id, ep.persona_id) as pid, SUM(pp.monto) as total')
                ->groupByRaw('COALESCE(pp.persona_id, ep.persona_id)')
                ->pluck('total', 'pid');
        };
        $pagadoTotal = $pagado();
        $pagadoMes = $pagado(now()->startOfMonth());

        $realizada = 0.0;
        $futura = 0.0;
        foreach (MusicoPersonal::get(['id', 'modalidad_pago', 'sueldo_mensual']) as $p) {
            if ($p->modalidad_pago === 'mensual') {
                $saldo = (float) $p->sueldo_mensual - (float) ($pagadoMes[$p->id] ?? 0);
                if ($saldo > 0.001) {
                    $realizada += $saldo;
                }
                continue;
            }
            $pag = (float) ($pagadoTotal[$p->id] ?? 0);
            $total = max(0.0, (float) ($asigTotal[$p->id] ?? 0) - $pag);
            $real = max(0.0, (float) ($asigPasado[$p->id] ?? 0) - $pag);
            $realizada += $real;
            $futura += max(0.0, $total - $real);
        }

        return ['realizada' => round($realizada, 2), 'futura' => round($futura, 2)];
    }

    /** Total que se le debe hoy al personal (shows pendientes + sueldos del mes pendientes). */
    public static function deudaPersonal(): float
    {
        $d = self::deudaPersonalDesglose();
        return round($d['realizada'] + $d['futura'], 2);
    }
}