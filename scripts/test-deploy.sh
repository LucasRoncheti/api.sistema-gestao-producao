#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
for script in scripts/*.sh; do bash -n "$script"; done
fixture=$(mktemp -d)
trap 'status=$?; if (( status != 0 )) && [[ -f "$fixture/output" ]]; then cat "$fixture/output" >&2; fi; rm -rf -- "$fixture"; exit "$status"' EXIT
export HOME="$fixture/home" GITHUB_ACTIONS=true
export DEPLOY_HOST=host.test.invalid DEPLOY_USER=deploy DEPLOY_PORT=65002
export DEPLOY_PATH=/home/deploy/domains/test.invalid/public_html/app-prod
export DEPLOY_HEALTHCHECK_URL=https://app.test.invalid/ VITE_API_URL=https://api.test.invalid
export DEPLOY_SSH_PRIVATE_KEY=fake-test-key DEPLOY_KNOWN_HOSTS=fake-test-host
unset DEPLOY_SSH_KEY_PATH DEPLOY_RUN_MIGRATIONS DEPLOY_RESTART_QUEUE DEPLOY_PHP_BIN
mkdir -p "$fixture/bin" "$fixture/payload/assets"
printf new > "$fixture/payload/index.html"
printf asset > "$fixture/payload/assets/new.js"
printf apache-new > "$fixture/payload/.htaccess"
tar -czf "$fixture/valid.tar.gz" -C "$fixture/payload" .
printf invalid > "$fixture/invalid.tar.gz"
count=0
ok() { count=$((count+1)); printf 'OK %s\n' "$*"; }
reject() { if "$@" > "$fixture/output" 2>&1; then cat "$fixture/output"; echo 'Esperava falha.' >&2; exit 1; fi; }
for name in DEPLOY_HOST DEPLOY_PATH DEPLOY_USER DEPLOY_KNOWN_HOSTS DEPLOY_SSH_PRIVATE_KEY; do
  reject env -u "$name" bash scripts/deploy.sh frontend "$fixture/valid.tar.gz" --check
  ok "configuração ausente: $name"
done
for path in '' '/' '/home/deploy' '../app-prod' '/home/deploy/domains/test.invalid/public_html/../app-prod' '/home/other/domains/test.invalid/public_html/app-prod'; do
  reject env DEPLOY_PATH="$path" bash scripts/deploy.sh frontend "$fixture/valid.tar.gz" --check
done
ok 'caminhos perigosos'
for name in DEPLOY_HOST DEPLOY_SSH_PRIVATE_KEY DEPLOY_KNOWN_HOSTS VITE_API_URL; do
  reject env "$name=SUBSTITUA_EXEMPLO.example.com" bash scripts/deploy.sh frontend "$fixture/valid.tar.gz" --check
done
ok 'placeholders'
reject bash scripts/deploy.sh frontend "$fixture/missing" --check
reject bash scripts/deploy.sh frontend "$fixture/invalid.tar.gz" --check
ok 'artefato ausente e inválido'
printf '#!/usr/bin/env bash\nexit 99\n' > "$fixture/bin/ssh"
cp "$fixture/bin/ssh" "$fixture/bin/scp"
chmod +x "$fixture/bin/ssh" "$fixture/bin/scp"
PATH="$fixture/bin:$PATH" bash scripts/deploy.sh frontend "$fixture/valid.tar.gz" --check
ok '--check sem SSH/SCP'
# O caminho Hostinger não existe no runner e deve passar apenas pela sintaxe.
mkdir -p "$fixture/backend/vendor" "$fixture/backend/public"
for name in artisan vendor/autoload.php public/index.php composer.json composer.lock; do printf new > "$fixture/backend/$name"; done
tar -czf "$fixture/backend.tar.gz" -C "$fixture/backend" .
backend_path=/home/deploy/domains/test.invalid/public_html/api-prod
hostinger_php=/opt/alt/php84/usr/bin/php
[[ ! -e "$hostinger_php" ]]
for php_value in "$hostinger_php" php "$hostinger_php"$'\r' $' \t'"$hostinger_php"$'\r\n ' ; do
  PATH="$fixture/bin:$PATH" DEPLOY_PATH="$backend_path" DEPLOY_PHP_BIN="$php_value" bash scripts/deploy.sh backend "$fixture/backend.tar.gz" --check
done
ok 'PHP somente remoto e espaços/CRLF nas bordas: --check sem SSH/SCP'
for php_value in ' ' '/usr/bin/php -v' '$(touch injected)' '/usr/bin/php;id' '/usr/bin/php`id`' '"/usr/bin/php"' 'DEPLOY_PHP_BIN=/usr/bin/php' '-php' '../php' '/usr/../bin/php' '/usr/bin/php'$'\n''id'; do
  reject env DEPLOY_PATH="$backend_path" DEPLOY_PHP_BIN="$php_value" bash scripts/deploy.sh backend "$fixture/backend.tar.gz" --check
  grep -q 'Binário PHP inválido' "$fixture/output"
done
ok 'PHP rejeita injeção, argumentos, atribuições e caminhos relativos inseguros'
# Simula somente o transporte; nenhum comando é executado em um servidor.
cat > "$fixture/bin/ssh" <<'MOCK'
#!/usr/bin/env bash
printf '%s\n' "${@: -1}" >> "$MOCK_SSH_LOG"
if [[ "${@: -1}" == *'mktemp -d'* ]]; then
  printf '/home/deploy/.linea-deploy/backend/transfer.test\n'
elif [[ "${@: -1}" == 'bash -s -- '* ]]; then
  cat > /dev/null
fi
MOCK
printf '#!/usr/bin/env bash\nexit 0\n' > "$fixture/bin/scp"
export MOCK_SSH_LOG="$fixture/ssh.log"
PATH="$fixture/bin:$PATH" DEPLOY_PATH="$backend_path" DEPLOY_PHP_BIN="$hostinger_php"$'\r\n' bash scripts/deploy.sh backend "$fixture/backend.tar.gz"
grep -q "bash -s -- backend .* $hostinger_php false false 0" "$MOCK_SSH_LOG"
ok 'transporte SSH recebe o caminho PHP remoto normalizado'
cat > "$fixture/bin/curl" <<'MOCK'
#!/usr/bin/env bash
if [[ -n "${MOCK_DELAY:-}" ]]; then sleep "$MOCK_DELAY"; fi
printf '%s' "${MOCK_HTTP:-200}"
MOCK
cat > "$fixture/bin/php-mock" <<'MOCK'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$HOME/php.log"
if [[ "$1" == -r && "$2" == *PHP_VERSION_ID* ]]; then
  [[ "${MOCK_PHP_PREFLIGHT_FAIL:-false}" != true ]]
  exit
fi
if [[ "$2" == down ]]; then touch storage/framework/down; fi
if [[ "$2" == up ]]; then rm -f storage/framework/down; fi
[[ "$2" != "${MOCK_PHP_FAIL:-never}" ]]
MOCK
chmod +x "$fixture/bin/curl" "$fixture/bin/php-mock"
export PATH="$fixture/bin:$PATH"
original_tar=$(command -v tar)
cat > "$fixture/bin/tar" <<MOCK
#!/usr/bin/env bash
if [[ "\${MOCK_BACKUP_FAIL:-false}" == true && "\$1" == -cf ]]; then exit 1; fi
exec '$original_tar' "\$@"
MOCK
chmod +x "$fixture/bin/tar"
setup() {
  kind=$1
  rm -rf -- "$HOME"
  leaf=app-prod; [[ "$kind" != backend ]] || leaf=api-prod
  root="$HOME/domains/test.invalid/public_html/$leaf"
  private="$HOME/.linea-deploy/$kind"
  mkdir -p "$root/assets" "$root/storage/framework" "$root/public/uploads" "$root/bootstrap/cache" "$private/transfer.test"
  printf old > "$root/index.html"; printf old > "$root/assets/old.js"
  printf secret > "$root/.env"; printf upload > "$root/public/uploads/user.txt"
  printf persistent > "$root/storage/data.txt"; printf apache > "$root/.htaccess"
  printf apache-public > "$root/public/.htaccess"; printf unmanaged > "$root/server.txt"
  if [[ "$kind" == backend ]]; then
    mkdir -p "$fixture/backend/vendor" "$fixture/backend/public" "$fixture/backend/app"
    for name in artisan vendor/autoload.php public/index.php composer.json composer.lock; do printf new > "$fixture/backend/$name"; done
    printf new > "$fixture/backend/public/.htaccess"
    tar -czf "$private/transfer.test/artifact.tar.gz" -C "$fixture/backend" .
  else cp "$fixture/valid.tar.gz" "$private/transfer.test/artifact.tar.gz"; fi
  hash=$(sha256sum "$private/transfer.test/artifact.tar.gz"); hash=${hash%% *}
}
remote() { bash scripts/deploy-direct.sh "$kind" "$root" "$private/transfer.test/artifact.tar.gz" "$hash" https://test.invalid/ "${REMOTE_PHP_BIN:-$fixture/bin/php-mock}" "${MIGRATIONS:-false}" "${QUEUE:-false}" "${KEEP:-0}"; }
preserved() {
  [[ $(cat "$root/.env") == secret && $(cat "$root/storage/data.txt") == persistent && $(cat "$root/public/uploads/user.txt") == upload && $(cat "$root/.htaccess") == apache && $(cat "$root/public/.htaccess") == apache-public && $(cat "$root/server.txt") == unmanaged ]]
}
setup backend; export REMOTE_PHP_BIN="$fixture/bin/missing-php"; reject remote; unset REMOTE_PHP_BIN
grep -q 'PHP configurado indisponível no servidor remoto' "$fixture/output"
[[ ! -d "$private/lock" && ! -f "$HOME/php.log" && $(cat "$root/index.html") == old ]]; preserved
ok 'PHP remoto inexistente interrompe antes de lock, backup e manutenção'
if [[ "$(uname -s)" != MINGW* ]]; then
  cp "$fixture/bin/php-mock" "$fixture/bin/non-executable-php"; chmod -x "$fixture/bin/non-executable-php"
  setup backend; export REMOTE_PHP_BIN="$fixture/bin/non-executable-php"; reject remote; unset REMOTE_PHP_BIN
  [[ ! -d "$private/lock" && ! -f "$HOME/php.log" ]]; preserved
  ok 'PHP remoto sem permissão de execução recusado'
fi
setup backend; export MOCK_PHP_PREFLIGHT_FAIL=true; reject remote; unset MOCK_PHP_PREFLIGHT_FAIL
grep -q 'Falha na verificação do PHP remoto' "$fixture/output"
! grep -q '^artisan ' "$HOME/php.log"
[[ ! -d "$private/lock" && ! -f "$root/storage/framework/down" && $(cat "$root/index.html") == old ]]; preserved
ok 'PHP remoto incompatível ou quebrado interrompe antes de Artisan e cópia'
for kind in frontend backend; do
  setup "$kind"; remote; preserved
  [[ -f "$root/assets/old.js" && ! -d "$private/lock" && ! -e "$private/transfer.test" ]]
  if [[ "$kind" == frontend ]]; then [[ $(cat "$root/index.html") == new ]]; fi
  if [[ "$kind" == backend ]]; then
    grep -q 'PHP_VERSION_ID < 80200' "$HOME/php.log"
    ! grep -q 'migrate\|queue:restart\|config:cache\|storage:link\|key:generate' "$HOME/php.log"
    [[ ! -f "$root/storage/framework/down" ]]
  fi
  ok "$kind: preservação, backup e flags false"
  setup "$kind"; hash=$(printf '%064d' 0); reject remote
  [[ $(cat "$root/index.html") == old ]]; preserved
  ok "$kind: SHA-256 inválido bloqueia cópia"
  setup "$kind"; export MOCK_BACKUP_FAIL=true; reject remote; unset MOCK_BACKUP_FAIL
  [[ $(cat "$root/index.html") == old ]]; preserved
  ok "$kind: backup falhou antes da atualização"
  for status in 302 500 000; do
    setup "$kind"; export MOCK_HTTP=$status; reject remote; unset MOCK_HTTP
    [[ $(cat "$root/index.html") == old ]]; preserved
    [[ ! -e "$root/assets/new.js" && ! -f "$root/storage/framework/down" ]]
    grep -q 'Arquivos anteriores restaurados' "$fixture/output"
  done
  ok "$kind: healthcheck rejeita redirect/erro e restaura arquivos"
  setup "$kind"; mkdir "$private/lock"; reject remote
  [[ $(cat "$root/index.html") == old ]]; preserved
  ok "$kind: lock impede concorrência"
done
setup backend; export MIGRATIONS=true QUEUE=true; remote; unset MIGRATIONS QUEUE
grep -q 'migrate --force' "$HOME/php.log"; grep -q 'queue:restart' "$HOME/php.log"
ok 'flags true executam migrations e fila'
setup backend; export MIGRATIONS=true MOCK_PHP_FAIL=migrate; reject remote; unset MIGRATIONS MOCK_PHP_FAIL
grep -q 'estado do banco exige avaliação' "$fixture/output"
[[ ! -f "$root/storage/framework/down" ]]; preserved
ok 'migration falhou: restaura arquivos, sai de manutenção, alerta sobre banco'
setup backend; export MOCK_PHP_FAIL=route:cache; reject remote; unset MOCK_PHP_FAIL
grep -q 'RESTAURAÇÃO FALHOU' "$fixture/output"; [[ ! -f "$root/storage/framework/down" ]]
ok 'falha do rollback não afirma restauração'
setup frontend; remote
backup=$(find "$private" -maxdepth 1 -type d -name 'backup-*' | head -n 1)
bash scripts/restore-backup.sh "$backup"
[[ $(cat "$root/index.html") == old && ! -f "$root/assets/new.js" ]]; preserved
ok 'restauração manual'
if [[ "$(uname -s)" != MINGW* ]]; then
  setup frontend; ln -s "$HOME/outside" "$root/assets/new.js"; reject remote
  ok 'link simbólico de destino recusado'
  setup backend; mkdir -p "$HOME/uploads"; ln -s "$HOME/uploads" "$root/public/storage"; remote
  [[ -L "$root/public/storage" ]]; ok 'link de uploads preservado'
  mkdir -p "$fixture/linked"; ln -s /etc/passwd "$fixture/linked/index.html"
  tar -czf "$fixture/link.tar.gz" -C "$fixture/linked" .
  reject bash scripts/deploy.sh frontend "$fixture/link.tar.gz" --check
  ok 'links no artefato recusados'
fi
# Artefatos fora da allowlist e arquivos obrigatórios vazios.
mkdir -p "$fixture/bad/storage"
printf x > "$fixture/bad/storage/data"
printf x > "$fixture/bad/index.html"
tar -czf "$fixture/bad.tar.gz" -C "$fixture/bad" .
reject bash scripts/deploy.sh frontend "$fixture/bad.tar.gz" --check
: > "$fixture/payload/index.html"
tar -czf "$fixture/empty.tar.gz" -C "$fixture/payload" .
reject bash scripts/deploy.sh frontend "$fixture/empty.tar.gz" --check
ok 'conteúdo proibido e entrada vazia'
setup frontend
remote
rm "$private/initialized"
export KEEP=1
mkdir "$private/transfer.test"; cp "$fixture/valid.tar.gz" "$private/transfer.test/artifact.tar.gz"
remote
[[ $(find "$private" -maxdepth 1 -name 'backup-*' -type d | wc -l) -eq 2 ]]
mkdir "$private/transfer.test"; cp "$fixture/valid.tar.gz" "$private/transfer.test/artifact.tar.gz"
remote
[[ $(find "$private" -maxdepth 1 -name 'backup-*' -type d | wc -l) -eq 1 ]]
unset KEEP
ok 'primeira publicação preserva backups; retenção explícita posterior'
setup frontend
export MOCK_DELAY=2
remote > "$fixture/first.log" 2>&1 &
first_pid=$!
for attempt in {1..100}; do [[ ! -d "$private/lock" ]] || break; sleep 0.1; done
reject remote
wait "$first_pid"
unset MOCK_DELAY
[[ ! -d "$private/lock" ]]
ok 'dois processos concorrentes: segundo recusado'
setup backend
export MOCK_PHP_FAIL=up
reject remote
unset MOCK_PHP_FAIL
[[ ! -f "$root/storage/framework/down" ]]
ok 'falha no artisan up limpa manutenção do deploy'
echo "$count grupos de verificações aprovados; fixtures locais, sem conexão remota."
