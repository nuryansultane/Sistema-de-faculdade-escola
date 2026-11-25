<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisões de nota (RF-75, RN-09): a pauta publicada não se altera; corrige-se por revisão, que guarda a nota
 * anterior, a nova, o motivo do pedido, a decisão e quem decidiu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revisoes_nota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pauta_linha_id')->constrained('pauta_linhas')->cascadeOnDelete();
            $table->string('estado', 20)->default('pedida'); // pedida, deferida, indeferida
            $table->text('motivo');
            $table->foreignId('pedida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('nota_anterior', 5, 2)->nullable();
            $table->decimal('nota_final_anterior', 5, 2)->nullable();
            $table->decimal('nota_nova', 5, 2)->nullable();
            $table->decimal('nota_final_nova', 5, 2)->nullable();
            $table->text('decisao')->nullable();
            $table->foreignId('decidida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decidida_em')->nullable();
            $table->timestamps();
            $table->index(['estado', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revisoes_nota');
    }
};
