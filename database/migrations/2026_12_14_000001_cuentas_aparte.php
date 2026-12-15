<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas aparte (minibús, sonido, sonidista...).
 * Solo agrega columnas vacías e índices: no modifica ningún dato guardado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('musicos_personal', 'cuenta_aparte')) {
            Schema::table('musicos_personal', function (Blueprint $t) {
                $t->boolean('cuenta_aparte')->default(false);
            });
        }

        if (!Schema::hasColumn('movimientos_financieros', 'cuenta_persona_id')) {
            Schema::table('movimientos_financieros', function (Blueprint $t) {
                $t->unsignedBigInteger('cuenta_persona_id')->nullable();
                $t->index(['cuenta_persona_id', 'estado'], 'mov_cuenta_persona_estado_idx');
            });
        }

        // Consultas rápidas de lo recibido por persona (miles de pagos)
        try {
            Schema::table('pagos_participantes', function (Blueprint $t) {
                $t->index(['persona_id', 'estado'], 'pp_persona_estado_idx');
            });
        } catch (\Throwable $e) {
            // ya existía un índice parecido
        }
    }

    public function down(): void
    {
        try {
            Schema::table('pagos_participantes', fn (Blueprint $t) => $t->dropIndex('pp_persona_estado_idx'));
        } catch (\Throwable $e) {
        }
        if (Schema::hasColumn('movimientos_financieros', 'cuenta_persona_id')) {
            Schema::table('movimientos_financieros', function (Blueprint $t) {
                $t->dropIndex('mov_cuenta_persona_estado_idx');
                $t->dropColumn('cuenta_persona_id');
            });
        }
        if (Schema::hasColumn('musicos_personal', 'cuenta_aparte')) {
            Schema::table('musicos_personal', fn (Blueprint $t) => $t->dropColumn('cuenta_aparte'));
        }
    }
};
