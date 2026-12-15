#!/usr/bin/env bash
# Funções compartilhadas pelo transporte, validação local e aplicação remota.
fail() { printf '%s\n' "$*" >&2; exit 1; }
normalize_php_bin() {
  local value=$1
  # Cópias de Variables podem trazer espaços ou CR/LF nas bordas.
  value="${value#"${value%%[![:space:]]*}"}"
  value="${value%"${value##*[![:space:]]}"}"
  [[ "$value" =~ ^[a-zA-Z0-9/_.-]+$ && "$value" != -* && "$value" != . && "$value" != ..
    && "$value" != */ && "$value" != *'//'*
    && "/$value/" != *'/../'* && "/$value/" != *'/./'*
    && ( "$value" == /* || "$value" != */* ) ]] || fail 'Binário PHP inválido. DEPLOY_PHP_BIN deve conter somente um caminho absoluto ou nome de executável, sem aspas, argumentos ou prefixo DEPLOY_PHP_BIN=.'
  printf '%s\n' "$value"
}
verify_remote_php() {
  local executable
  executable=$(command -v "$1") || fail 'PHP configurado indisponível no servidor remoto.'
  [[ -f "$executable" && -x "$executable" ]] || fail 'PHP configurado não é um arquivo executável no servidor remoto.'
  "$1" -r 'if (PHP_SAPI !== "cli" || PHP_VERSION_ID < 80200) { fwrite(STDERR, "Deploy exige PHP CLI 8.2 ou superior.\n"); exit(1); } echo "PHP remoto validado: ", PHP_VERSION, " (", PHP_SAPI, ")\n";' || fail 'Falha na verificação do PHP remoto; nenhum arquivo da aplicação foi alterado.'
}
validate_artifact() {
  local kind=$1 archive=$2 manifest=$3 entry type normalized original
  [[ -s "$archive" && ! -L "$archive" ]] || fail 'Artefato inexistente ou vazio.'
  tar -tzf "$archive" > "$manifest.names" || fail 'Artefato inválido.'
  tar -tvzf "$archive" > "$manifest.types" || fail 'Artefato inválido.'
  while IFS= read -r entry; do
    type=${entry:0:1}
    [[ "$type" == - || "$type" == d ]] || fail 'Artefato contém links ou arquivos especiais.'
  done < "$manifest.types"
  : > "$manifest"
  while IFS= read -r entry; do
    normalized=${entry#./}; normalized=${normalized%/}
    [[ -z "$normalized" || "$normalized" == . ]] && continue
    [[ "$normalized" =~ ^[a-zA-Z0-9_.@+/-]+$ && "$normalized" != /* && "$normalized" != *'//'*
      && "/$normalized/" != *'/../'* && "/$normalized/" != *'/./'* ]] || fail 'Caminho inseguro no artefato.'
    [[ "/$normalized/" != *'/.env'* && "/$normalized/" != *'/.git/'* && "/$normalized/" != *'/node_modules/'* ]] || fail 'Artefato contém arquivos privados.'
    if [[ "$kind" == frontend ]]; then
      case "$normalized" in
        assets|assets/*|img|img/*|logo|logo/*|pages|pages/*|sounds|sounds/*|index.html|sw.js|registerSW.js|workbox-*.js|manifest*.webmanifest|updates*.json|icon*-192x192.png|icon*-512x512.png|favicon.ico|robots.txt|.htaccess) ;;
        *) fail "Arquivo fora do build permitido: $normalized" ;;
      esac
    else
      case "$normalized" in
        storage|storage/*|public/storage|public/storage/*|public/uploads|public/uploads/*|bootstrap/cache/*.php|database/*.sqlite*|database/*.db) fail 'Artefato contém dados persistentes ou caches locais.' ;;
      esac
      case "$normalized" in
        app|app/*|bootstrap|bootstrap/*|config|config/*|database|database/*|resources|resources/*|routes|routes/*|vendor|vendor/*|public|public/index.php|public/.htaccess|public/favicon.ico|public/robots.txt|artisan|composer.json|composer.lock) ;;
        *) fail "Arquivo fora da aplicação permitida: $normalized" ;;
      esac
    fi
    printf '%s\n' "$normalized" >> "$manifest"
  done < "$manifest.names"
  sort "$manifest" | uniq -d > "$manifest.duplicates"
  [[ ! -s "$manifest.duplicates" ]] || fail 'Artefato contém entradas duplicadas.'
  if [[ "$kind" == frontend ]]; then
    grep -qx 'index.html' "$manifest" || fail 'Artefato sem index.html.'
    original=index.html
    if grep -Fxq './index.html' "$manifest.names"; then original=./index.html; fi
    [[ $(tar -xOzf "$archive" "$original" | wc -c) -gt 0 ]] || fail 'index.html vazio.'
  else
    for entry in artisan vendor/autoload.php public/index.php composer.json composer.lock; do
      grep -qx "$entry" "$manifest" || fail "Artefato incompleto: $entry"
      original=$entry
      if grep -Fxq "./$entry" "$manifest.names"; then original="./$entry"; fi
      [[ $(tar -xOzf "$archive" "$original" | wc -c) -gt 0 ]] || fail "Arquivo obrigatório vazio: $entry"
    done
  fi
}
