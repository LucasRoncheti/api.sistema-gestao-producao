# Instalação da API

## Pré-requisitos

- PHP 8.2 ou superior e extensões exigidas pelo Laravel;
- Composer 2;
- Node.js/npm para os assets do esqueleto Laravel;
- um banco suportado pelo Laravel. O `.env.example` usa SQLite por padrão.

## Instalação manual

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
```

No Windows PowerShell, use `Copy-Item .env.example .env` no lugar de `cp`.
Não sobrescreva um `.env` existente.

Para executar:

```bash
composer dev
```

Esse script inicia servidor HTTP, worker de fila, Pail e Vite em paralelo. Para
uma instalação inicial automatizada, `composer setup` instala dependências, cria
o `.env` apenas se ausente, gera a chave, migra e builda os assets.

## Configuração

Copie somente nomes e valores apropriados ao ambiente a partir de
`.env.example`. Os grupos relevantes são:

- aplicação, URL e banco (`APP_*`, `DB_*`);
- sessão/Sanctum e CORS;
- integração VHSYS (`API_ACCESS_TOKEN`, `API_SECRET_ACCESS_TOKEN`,
  `URL_API_EXTERNAL`);
- suporte (`WIDGET_USER_IDENTITY_SECRET`, `SUPPORT_API_TOKEN`,
  `SUPPORT_SYSTEM_NAME`);
- fila, cache, armazenamento, e-mail e backup.

Nunca registre valores secretos na documentação ou no Git.

## Dados iniciais

`php artisan db:seed` executa `DatabaseSeeder`, incluindo
`StageChecklistItemsSeeder`. O seeder localiza nomes equivalentes das etapas,
cria a etapa quando necessário e não duplica perguntas com a mesma descrição.

## Validação

```bash
composer test
./vendor/bin/pint --test
```
