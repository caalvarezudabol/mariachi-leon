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
        $gastos = (float) self::sinGastosDeFondos(MovimientoFinanciero::valido()->egresos())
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
        $eGas = $porMetodo(self::sinGastosDeFondos(MovimientoFinanciero::valido()->egresos())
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
                . "WHERE mp.id = {$ep}.persona_id AND (mp.tipo IN ('Transporte', 'Sonido') OR mp.cuenta_aparte = 1) AND ev.fecha_evento >= ?)",
            [self::MINIBUS_DESDE]
        );
    }

    /**
     * Cuentas aparte: el minibús (personal tipo Transporte), el sonido (tipo Sonido) y cada persona marcada
     * "Maneja cuenta aparte" (ej. el sonidista). Solo define quién es cada una; los números salen de fondo().
     */
    public static function definirCuentas(): array
    {
        $personas = MusicoPersonal::query()
            ->where(fn($q) => $q->whereIn('tipo', self::TIPOS_FONDO)->orWhere('cuenta_aparte', 1))
            ->orderBy('id')->get(['id', 'nombre_completo', 'tipo']);

        $grupos = [];
        foreach ($personas as $p) {
            $k = $p->tipo === 'Transporte' ? 'minibus' : ($p->tipo === 'Sonido' ? 'sonido' : 'p' . $p->id);
            $grupos[$k][] = $p;
        }

        $out = [];
        $orden = array_values(array_unique(array_merge(['minibus', 'sonido'], array_keys($grupos))));
        foreach ($orden as $k) {
            $ps = $grupos[$k] ?? [];
            if (!$ps) {
                continue;
            }
            $ids = array_map(fn($p) => (int) $p->id, $ps);
            $unico = count($ps) === 1 ? $ps[0]->nombre_completo : null;
            if ($k === 'minibus') {
                $c = ['nombre' => 'Minibús', 'icono' => 'fa-van-shuttle', 'color' => 'text-gold-600 dark:text-gold-400', 'cat' => self::MINIBUS_CATEGORIA, 'like' => '%mini%'];
            } elseif ($k === 'sonido') {
                $c = ['nombre' => $unico ?: 'Sonido', 'icono' => 'fa-volume-high', 'color' => 'text-violet-600 dark:text-violet-400', 'cat' => self::SONIDO_CATEGORIA, 'like' => null];
            } else {
                $c = ['nombre' => $unico, 'icono' => 'fa-microphone-lines', 'color' => 'text-sky-600 dark:text-sky-400', 'cat' => null, 'like' => null];
            }
            $out[] = ['clave' => $k, 'ids' => $ids, 'principal' => $ids[0]] + $c;
        }

        return $out;
    }

    /** Todas las cuentas aparte con sus números (efectivo y QR por separado). Se calcula una sola vez por pedido. */
    public static function cuentas(?string $desde = null, ?string $hasta = null): array
    {
        static $memo = [];
        $key = ($desde ?? '') . '|' . ($hasta ?? '');
        if (!isset($memo[$key])) {
            $memo[$key] = array_map(
                fn($c) => $c + self::fondo($c['ids'], $c['cat'], $c['like'], $desde, $hasta),
                self::definirCuentas()
            );
        }

        return $memo[$key];
    }

    /** Una cuenta por su clave ('minibus', 'sonido' o 'p<id>'); ceros si no existe. */
    public static function cuenta(string $clave, ?string $desde = null, ?string $hasta = null): array
    {
        foreach (self::cuentas($desde, $hasta) as $c) {
            if ($c['clave'] === $clave) {
                return $c;
            }
        }

        return ['clave' => $clave, 'nombre' => '', 'ids' => []] + self::fondo([], null, null, $desde, $hasta);
    }

    /**
     * Fondo Minibús: lo asignado al Minibus en eventos ya realizados (no cancelados), desde que empezó el sistema,
     * cuyo contrato el cliente ya pagó completo, menos los gastos del minibús y lo que ya se le entregó como pago.
     * 'pendiente' = lo que entrará al fondo cuando esos clientes terminen de pagar.
     * No mueve la caja: aparta dinero que ya está en caja.
     */
    public static function minibus(?string $desde = null, ?string $hasta = null): array
    {
        return self::cuenta('minibus', $desde, $hasta);
    }

    /** Fondo Sonido: igual que el minibús, para el personal tipo Sonido. */
    public static function sonido(?string $desde = null, ?string $hasta = null): array
    {
        return self::cuenta('sonido', $desde, $hasta);
    }

    /** Condición de los gastos de una cuenta: los marcados con su persona y los antiguos que se reconocían por categoría. */
    private static function gastosDeCuenta($q, array $ids, ?string $categoria, ?string $like)
    {
        return $q->where(function ($w) use ($ids, $categoria, $like) {
            $w->whereIn('cuenta_persona_id', $ids ?: [0]);
            if ($categoria) {
                $w->orWhere(fn($v) => $v->whereNull('cuenta_persona_id')->where(
                    fn($x) => $like ? $x->where('categoria', $categoria)->orWhere('concepto', 'like', $like) : $x->where('categoria', $categoria)
                ));
            }
        });
    }

    /** Últimos gastos de una cuenta ('minibus', 'sonido' o 'p<id>'): los mismos que se restan en su saldo. */
    public static function gastosFondo(string $clave, int $limite = 8)
    {
        $c = collect(self::definirCuentas())->firstWhere('clave', $clave);
        if (!$c) {
            return collect();
        }

        return self::gastosDeCuenta(MovimientoFinanciero::valido()->egresos(), $c['ids'], $c['cat'], $c['like'])
            ->orderByDesc('fecha')->orderByDesc('id')->limit($limite)->get();
    }

    /** Cálculo de una cuenta aparte para un grupo de personas (ids). Efectivo y QR por separado. */
    private static function fondo(array $ids, ?string $categoria, ?string $like, ?string $desde, ?string $hasta): array
    {
        $vacio = [
            'eventos' => 0,
            'acumulado' => 0.0,
            'pendiente' => 0.0,
            'gastado' => 0.0,
            'entregado' => 0.0,
            'saldo' => 0.0,
            'en_mano' => 0.0,
            'entregado_ef' => 0.0,
            'entregado_qr' => 0.0,
            'gastado_ef' => 0.0,
            'gastado_qr' => 0.0,
            'en_mano_ef' => 0.0,
            'en_mano_qr' => 0.0,
        ];
        if (!$ids) {
            return $vacio;
        }

        $base = fn() => DB::table('evento_participantes as ep')
            ->join('eventos as e', 'e.id', '=', 'ep.evento_id')
            ->leftJoin('contratos as c', function ($j) {
                $j->on('c.evento_id', '=', 'e.id')->whereNull('c.deleted_at');
            })
            ->whereIn('ep.persona_id', $ids)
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

        // Por método (todo lo que no es efectivo cuenta como QR)
        $porMetodo = function ($filas) {
            $r = ['Efectivo' => 0.0, 'QR' => 0.0];
            foreach ($filas as $x) {
                $r[str_contains(strtoupper((string) $x->m), 'EFECTIVO') ? 'Efectivo' : 'QR'] += (float) $x->t;
            }
            return $r;
        };

        $gas = $porMetodo(self::gastosDeCuenta(MovimientoFinanciero::valido()->egresos(), $ids, $categoria, $like)
            ->when($desde, fn($q) => $q->whereDate('fecha', '>=', $desde))
            ->when($hasta, fn($q) => $q->whereDate('fecha', '<=', $hasta))
            ->selectRaw('UPPER(metodo_pago) as m, SUM(monto) as t')->groupByRaw('UPPER(metodo_pago)')->get());

        // Lo que ya se le entregó como pago de personal (ya salió de caja)
        $ent = $porMetodo(DB::table('pagos_participantes as pp')
            ->leftJoin('evento_participantes as ep', 'ep.id', '=', 'pp.evento_participante_id')
            ->where('pp.estado', 'Valido')
            ->where(fn($q) => $q->whereIn('pp.persona_id', $ids)
                ->orWhere(fn($w) => $w->whereNull('pp.persona_id')->whereIn('ep.persona_id', $ids)))
            ->when($desde, fn($q) => $q->whereRaw(self::fechaPagoSql('pp.fecha_pago') . ' >= ?', [$desde . ' 00:00:00']))
            ->when($hasta, fn($q) => $q->whereRaw(self::fechaPagoSql('pp.fecha_pago') . ' <= ?', [$hasta . ' 23:59:59']))
            ->selectRaw('UPPER(pp.metodo_pago) as m, SUM(pp.monto - COALESCE(pp.aporte_fondo, 0)) as t')
            ->groupByRaw('UPPER(pp.metodo_pago)')->get());

        $gastado = $gas['Efectivo'] + $gas['QR'];
        $entregado = $ent['Efectivo'] + $ent['QR'];

        return [
            'eventos' => (int) ($pagado->eventos ?? 0),
            'acumulado' => $acumulado,
            'pendiente' => $pendiente,
            'gastado' => $gastado,
            'entregado' => $entregado,
            // Saldo de la cuenta: lo que entró por sus shows menos lo que ya se le pagó y lo que gastó. Es lo que sigue en la caja para ella.
            'saldo' => round($acumulado - $gastado - $entregado, 2),
            // Lo que la persona tiene en su poder: lo que ya recibió menos lo gastado (solo para mostrar; no mueve la caja)
            'en_mano' => round($entregado - $gastado, 2),
            'entregado_ef' => $ent['Efectivo'],
            'entregado_qr' => $ent['QR'],
            'gastado_ef' => $gas['Efectivo'],
            'gastado_qr' => $gas['QR'],
            'en_mano_ef' => round($ent['Efectivo'] - $gas['Efectivo'], 2),
            'en_mano_qr' => round($ent['QR'] - $gas['QR'], 2),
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

    /** Lo que realmente se puede gastar: caja (ya sin fondo común) menos lo apartado para las cuentas aparte. */
    public static function disponible(): array
    {
        $caja = self::saldos();
        $total = (float) array_sum($caja);
        $reservas = [];
        $reservado = 0.0;
        foreach (self::cuentas() as $c) {
            $r = max(0.0, (float) $c['saldo']);
            // La caja de cada cuenta es su saldo: lo que sigue en la caja general apartado para ella
            $reservas[$c['clave']] = [
                'nombre' => $c['nombre'],
                'reservado' => $r,
                'saldo' => (float) $c['saldo'],
                'total' => round((float) $c['saldo'], 2),
            ];
            $reservado += $r;
        }

        return [
            'caja' => $total,
            'efectivo' => (float) $caja['Efectivo'],
            'qr' => (float) $caja['QR'],
            'minibus' => (float) ($reservas['minibus']['reservado'] ?? 0),
            'sonido' => (float) ($reservas['sonido']['reservado'] ?? 0),
            'cuentas' => $reservas,
            'reservado' => $reservado,
            'disponible' => round($total - $reservado, 2),
            // Las cajas juntas: caja general (libre) + el saldo de cada cuenta aparte = lo que hay en la caja
            'total_cuentas' => round($reservado, 2),
            'dinero_total' => round($total, 2),
        ];
    }

    /**
     * Quita de una consulta de movimientos los gastos de las cuentas aparte (minibús, sonido, etc.):
     * salen de la plata que ya se les entregó, no de la caja.
     */
    public static function sinGastosDeFondos($q)
    {
        return $q->whereNull('cuenta_persona_id')
            ->where(fn($w) => $w->whereNull('categoria')->orWhereNotIn('categoria', [self::MINIBUS_CATEGORIA, self::SONIDO_CATEGORIA]))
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