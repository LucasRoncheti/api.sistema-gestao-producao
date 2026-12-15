# API de Produção Linea

Backend Laravel 12/PHP 8.2 do sistema de gestão de produção. O frontend React
fica no repositório irmão `../app.producao.linea`.

## Recursos principais

- autenticação por senha ou PIN com Laravel Sanctum e cookie HttpOnly;
- perfis `admin`, `operator` e `painel`;
- pedidos e produtos sincronizados com VHSYS;
- configuração de etapas, filas, paralelismo e checklists;
- operação de produção com início, pausa, retorno e conclusão;
- dashboards administrativo, operacional e painel de fábrica;
- etiquetas, fila do consumidor Electron, logs e widget de suporte.

O merge de 23/07/2026 adicionou o relatório de saída por produto e os checklists
de conclusão por etapa. Consulte [docs/CHANGELOG.md](docs/CHANGELOG.md).

## Desenvolvimento

```bash
composer install
php artisan migrate
composer dev
```

Validações:

```bash
composer test
./vendor/bin/pint --test
```

`composer setup` automatiza a instalação inicial, incluindo criação do `.env`
quando ausente, geração da chave, migrations e build dos assets.

## Recuperar histórico de migrations de um banco existente

Quando as tabelas existem, mas faltam registros em `migrations`, use:

```bash
php artisan migrate:reconcile --dry-run
php artisan migrate:reconcile
```

O comando percorre as pendentes na ordem do Laravel. Para migrations compostas
exclusivamente de chamadas literais `Schema::create` com declarações `$table`,
confere todas as tabelas, nomes de colunas, índices e chaves estrangeiras.
Se tudo existir, registra a migration no lote `0` sem recriar a tabela.
Se nenhuma tabela existir, executa a migration normalmente. Estruturas parciais
interrompem o processo sem registrar sucesso. Migrations com alterações de
tabelas, condições, SQL ou atualização de dados são executadas normalmente;
erros interrompem o comando e nunca são convertidos em sucesso.

A conferência reconhece as substituições das UNIQUEs de
`product_supply_compositions` e `stock_reservations` realizadas pela migration
`2026_08_04_000001_add_stock_and_product_variations`: exige a nova UNIQUE por
variações e as respectivas chaves estrangeiras. Não recria os índices antigos,
pois eles impediriam combinações de variações válidas no schema atual.

A conferência não compara tipos, tamanhos, defaults, nulabilidade ou conteúdo
dos dados: use esta recuperação para tabelas cuja origem nas migrations do
projeto já seja conhecida. Não é uma ferramenta geral de comparação de schemas.
A prévia não grava nada e termina na primeira migration que precisa executar,
pois as próximas verificações dependem da estrutura resultante dessa execução.

Aceita `--database=conexao`, `--path=database/migrations/arquivo.php` (repetível)
e `--force` para execução em produção. Não execute junto com outro processo de
migrations. Após a recuperação, volte a usar `php artisan migrate` normalmente.

O lote `0` identifica apenas o histórico recuperado; ele **não protege contra
remoção de tabelas**. `migrate:reset`, `migrate:refresh` e até `migrate:rollback`
(quando `0` for o último lote) podem executar o `down()` dessas migrations.

## Documentação

- [API e contratos](docs/API.md)
- [Arquitetura](docs/ARCHITECTURE.md)
- [Instalação](docs/INSTALL.md)
- [Uso local](docs/USAGE.md)
- [Segurança](docs/SECURITY.md)
- [Changelog](docs/CHANGELOG.md)
- [CI/CD e deploy direto na Hostinger](../app.producao.linea/docs/deployment.md)
- [Documentação compartilhada com o frontend](../app.producao.linea/docs/README.md)
