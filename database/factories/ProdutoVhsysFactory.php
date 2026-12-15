<?php

namespace Database\Factories;

use App\Models\ProdutoVhsys;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProdutoVhsysFactory extends Factory
{
    protected $model = ProdutoVhsys::class;

    public function definition(): array
    {
        $id = fake()->unique()->numberBetween(100000, 99999999);
        $cost = fake()->randomFloat(4, 30, 900);

        return [
            'id_vhsys' => $id,
            'codigo' => 'DEMO-'.$id,
            'nome' => 'Produto Demo '.fake()->words(3, true),
            'descricao' => fake()->sentence(),
            'preco_venda' => $cost * fake()->randomFloat(2, 1.4, 2.8),
            'preco_custo' => $cost,
            'unidade' => 'UN',
            'estoque_informado' => fake()->numberBetween(0, 100),
            'categoria' => fake()->randomElement(['Cadeiras', 'Poltronas', 'Lavatórios', 'Mesas']),
            'marca' => 'Linea Demo',
            'ativo' => true,
            'dados_json' => ['origem' => 'seeder', 'demo' => true],
            'sincronizado_em' => now()->subMinutes(fake()->numberBetween(1, 10000)),
            'stock_type' => 'product',
        ];
    }
}
