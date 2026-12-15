# Guia de instalação

Este guia descreve a configuração de desenvolvimento da China Park Voucher API. O projeto usa Laravel 12, PHP 8.2+ e banco de dados relacional (SQLite por padrão), além de uma toolchain Node para empacotar assets.

## Pré-requisitos

- PHP 8.2 ou superior com as extensões `pdo`, `pdo_sqlite` ou o driver do banco que você pretende usar.
- [Composer](https://getcomposer.org) 2.x.
- Node.js 18+ e npm para tarefas de build front-end.
- Um banco de dados suportado pelo Laravel (SQLite, MySQL, PostgreSQL etc.). O `.env.example` vem configurado para SQLite, mas você pode alterar as variáveis `DB_*` conforme necessário.【F:.env.example†L1-L39】

## Passo a passo

1. **Clonar o repositório**
   ```bash
   git clone git@github.com:sua-org/api.chinapark.voucher.git
   cd api.chinapark.voucher
   ```

2. **Instalar dependências PHP**
   ```bash
   composer install
   ```

3. **Configurar variáveis de ambiente**
   - Copie o arquivo de exemplo e gere a chave da aplicação:
     ```bash
     cp .env.example .env
     php artisan key:generate
     ```
   - Ajuste o bloco `DB_*` e defina `EXPIRED_KEY` com a mesma chave que será usada pela automação de expiração de vouchers.【F:app/Http/Controllers/Api/V1/VoucherController.php†L323-L336】
   - Configure as variáveis `CORS_ALLOWED_ORIGINS`/`CORS_ALLOWED_ORIGINS_PATTERNS` conforme os domínios que irão consumir a API.【F:config/cors.php†L1-L34】

4. **Criar estrutura de banco**
   - Execute as migrações incluídas:
     ```bash
     php artisan migrate
     ```
   - Caso a base ainda não possua as tabelas de vouchers, movimentos e logs, crie-as conforme o modelo de dados descrito em [ARCHITECTURE.md](ARCHITECTURE.md).

5. **Instalar dependências front-end** (opcional, apenas se for trabalhar com assets/Vite):
   ```bash
   npm install
   npm run build
   ```

6. **Executar a suíte de testes** para garantir que o ambiente está consistente:
   ```bash
   php artisan test
   ```

7. **Iniciar o servidor de desenvolvimento**:
   ```bash
   php artisan serve
   ```

## Scripts úteis

- `composer run setup` — Automatiza instalação de dependências, geração de chave, migrações e build do front-end.【F:composer.json†L26-L38】
- `composer run dev` — Sobe o servidor HTTP, listener de filas, logs e Vite em paralelo para desenvolvimento.【F:composer.json†L39-L44】
- `composer run test` — Limpa o cache de configuração e executa os testes PHPUnit.【F:composer.json†L45-L49】

## Próximos passos

- Siga o [USAGE.md](USAGE.md) para autenticar e testar os endpoints.
- Consulte [SECURITY.md](SECURITY.md) para revisar permissões, papéis e boas práticas antes de publicar em produção.
