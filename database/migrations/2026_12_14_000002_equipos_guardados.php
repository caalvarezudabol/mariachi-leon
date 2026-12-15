<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tabla nueva para los equipos guardados. No toca ninguna tabla existente. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('equipos_guardados')) {
            Schema::create('equipos_guardados', function (Blueprint $t) {
                $t->id();
                $t->string('nombre', 60);
                $t->json('integrantes');
                $t->unsignedBigInteger('user_id')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('equipos_guardados');
    }
};
