<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('produtos_vhsys')) {
            return;
        }

        Schema::create('produtos_vhsys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_vhsys')->unique();
            $table->string('codigo')->nullable()->index();
            $table->string('nome')->index();
            $table->text('descricao')->nullable();
            $table->decimal('preco_venda', 15, 4)->nullable();
            $table->decimal('preco_custo', 15, 4)->nullable();
            $table->string('unidade', 30)->nullable();
            $table->decimal('estoque_informado', 15, 4)->nullable();
            $table->string('categoria')->nullable();
            $table->string('marca')->nullable();
            $table->boolean('ativo')->default(true);
            $table->json('dados_json');
            $table->timestamp('sincronizado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('produtos_vhsys');
    }
};
