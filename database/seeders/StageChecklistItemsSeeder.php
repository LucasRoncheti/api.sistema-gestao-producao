<?php

namespace Database\Seeders;

use App\Models\Stage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StageChecklistItemsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach ($this->checklists() as $checklist) {
                $stage = $this->resolveStage(
                    $checklist['stage_key'],
                    $checklist['stage_name'],
                    $checklist['aliases'],
                );

                foreach ($checklist['items'] as $index => $description) {
                    $stage->checklistItems()->updateOrCreate(
                        ['description' => $description],
                        ['position' => $index + 1],
                    );
                }
            }
        });
    }

    private function resolveStage(
        string $stageKey,
        string $stageName,
        array $aliases,
    ): Stage {
        $acceptedNames = collect([$stageName, ...$aliases])
            ->map(fn (string $name): string => $this->normalize($name));

        $stage = Stage::query()
            ->get()
            ->first(fn (Stage $candidate): bool => $acceptedNames->contains(
                $this->normalize($candidate->stage_name),
            ));

        if ($stage) {
            return $stage;
        }

        return Stage::query()->firstOrCreate(
            ['stage_key' => $stageKey],
            [
                'stage_name' => $stageName,
                'active' => true,
            ],
        );
    }

    private function normalize(string $value): string
    {
        return Str::of($value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
    }

    private function checklists(): array
    {
        return [
            [
                'stage_key' => 'corte-costura',
                'stage_name' => 'Corte e Costura',
                'aliases' => ['Costura', 'Corte/Costura', 'Corte Costura'],
                'items' => [
                    'Tecido conforme pedido (cor e tipo)',
                    'Molde correto (desenho, modelo e tamanho)',
                    'Costura reta e alinhada',
                    'Sem falhas na costura (pontos soltos, repuxos)',
                    'Linha firme e bem arrematada',
                    'Espuma corretamente acoplada ao tecido',
                    'Peça limpa, sem manchas ou danos',
                ],
            ],
            [
                'stage_key' => 'montagem-estrutura',
                'stage_name' => 'Montagem Estrutura',
                'aliases' => ['Marcenaria', 'Marcenaria Miguel', 'Montagem de Estrutura', 'Estrutura'],
                'items' => [
                    'A estrutura está completa, sem peças faltantes?',
                    'As furações estão corretas conforme gabarito?',
                    'As porcas garras estão bem fixadas?',
                    'A estrutura está firme, sem defeitos e sem barulho?',
                    'O acabamento básico foi realizado (sem farpas)?',
                    'A estrutura está pronta para receber a espuma?',
                    'Os grampos estão bem fixados?',
                ],
            ],
            [
                'stage_key' => 'espumaria',
                'stage_name' => 'Espumaria',
                'aliases' => [],
                'items' => [
                    'A espuma está bem colada, sem descolamento?',
                    'O formato da espuma acompanha corretamente a cadeira?',
                    'Não há excesso ou desnível grosseiro de espuma?',
                    'As furações (braços/estrutura) continuam visíveis?',
                    'O assento foi percintado corretamente?',
                    'A cadeira está firme?',
                ],
            ],
            [
                'stage_key' => 'estofaria',
                'stage_name' => 'Estofaria',
                'aliases' => ['Tapeçaria', 'Tapecaria'],
                'items' => [
                    'O tecido está bem esticado e alinhado?',
                    'Os grampos estão firmes e bem posicionados?',
                    'Pé, pistão e braços estão corretamente encaixados?',
                    'O acabamento está correto?',
                    'O produto está apto para o cliente final?',
                    'As peças cromadas estão limpas para montagem?',
                ],
            ],
            [
                'stage_key' => 'embalagem',
                'stage_name' => 'Embalagem',
                'aliases' => [],
                'items' => [
                    'A cadeira/kit está conforme o pedido (modelo, cor e desenho)?',
                    'O acabamento final está OK?',
                    'A cadeira está funcionando corretamente?',
                    'A cadeira foi limpa, hidratada e protegida com plástico bolha?',
                    'A caixa está identificada corretamente com o pedido?',
                    'A cadeira está completa com todos os itens obrigatórios?',
                ],
            ],
            [
                'stage_key' => 'mdf',
                'stage_name' => 'MDF',
                'aliases' => ['MDF Geraldo', 'Peças em MDF', 'Fabricação MDF'],
                'items' => [
                    'O MDF corresponde ao projeto da mesa (cor, padrão e espessura)?',
                    'As peças foram cortadas nas medidas especificadas?',
                    'Os cortes estão retos e as peças estão no esquadro?',
                    'As furações e usinagens estão nas posições e diâmetros corretos?',
                    'As bordas e fitas de acabamento estão bem coladas e sem rebarbas?',
                    'As superfícies estão limpas, sem riscos, lascas ou danos?',
                    'Todas as peças estão identificadas conforme o pedido e o modelo da mesa?',
                    'O conjunto está completo e liberado para montagem?',
                ],
            ],
        ];
    }
}
