<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pautas, parte 2 (RF-74, RN-03): a época especial (cada estudante entra com o motivo da admissão) e o fecho da
 * pauta publicada, depois do qual já não se pedem revisões.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pautas', function (Blueprint $table) {
            $table->dateTime('fechada_em')->nullable()->after('publicada_por');
            $table->foreignId('fechada_por')->nullable()->after('fechada_em')->constrained('users')->nullOnDelete();
        });
        Schema::table('pauta_linhas', function (Blueprint $table) {
            $table->string('observacao', 300)->nullable()->after('situacao'); // época especial: porque foi admitido
        });
    }

    public function down(): void
    {
        Schema::table('pauta_linhas', function (Blueprint $table) {
            $table->dropColumn('observacao');
        });
        Schema::table('pautas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fechada_por');
            $table->dropColumn('fechada_em');
        });
    }
};
