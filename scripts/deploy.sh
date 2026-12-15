#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
export LC_ALL=C
cd "$(dirname "$0")/.."
# A configuração local é código Bash confiável; o GitHub lê somente vars/secrets.
if [[ -z "${GITHUB_ACTIONS:-}" && -f .env.cicd ]]; then
  set -a
  source <(sed 's/\r$//' .env.cicd)
  set +a
fi
source scripts/artifact.sh
kind=${1:?Uso: bash scripts/deploy.sh frontend|backend arquivo.tar.gz [--check]}
artifact=${2:?Informe o artefato criado pelo CI.}
[[ "$kind" == frontend || "$kind" == backend ]] || fail 'Tipo de aplicação inválido.'
[[ $# -eq 2 || ( $# -eq 3 && "$3" == --check ) ]] || fail 'Argumentos inválidos.'
for name in DEPLOY_HOST DEPLOY_USER DEPLOY_PATH DEPLOY_KNOWN_HOSTS DEPLOY_HEALTHCHECK_URL; do
  [[ -n "${!name:-}" ]] || fail "Preencha $name antes de publicar."
done
for name in DEPLOY_HOST DEPLOY_USER DEPLOY_PATH DEPLOY_HEALTHCHECK_URL DEPLOY_SSH_PRIVATE_KEY DEPLOY_SSH_KEY_PATH DEPLOY_KNOWN_HOSTS VITE_API_URL; do
  [[ "${!name:-}" != *SUBSTITUA_* && "${!name:-}" != *example.com* ]] || fail "Substitua o valor de exemplo de $name antes de publicar."
done
if [[ "$kind" == frontend ]]; then
  [[ "${VITE_API_URL:-}" =~ ^https://[^[:space:]]+$ ]] || fail 'Preencha VITE_API_URL com uma URL HTTPS.'
fi
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ ]] || fail 'Host inválido.'
[[ "$DEPLOY_USER" =~ ^[a-zA-Z_][a-zA-Z0-9_-]*$ ]] || fail 'Usuário SSH inválido.'
leaf=app-prod; [[ "$kind" != backend ]] || leaf=api-prod
[[ "$DEPLOY_PATH" =~ ^/home/([a-zA-Z0-9_-]+)/domains/([a-zA-Z0-9][a-zA-Z0-9.-]*)/public_html/([a-zA-Z0-9-]+)$ && "${BASH_REMATCH[1]}" == "$DEPLOY_USER" && "${BASH_REMATCH[3]}" == "$leaf" ]] || fail 'DEPLOY_PATH deve ser o diretório Hostinger absoluto da aplicação (app-prod/api-prod), dentro da home do usuário SSH.'
[[ "$DEPLOY_HEALTHCHECK_URL" =~ ^https://[^[:space:]]+$ ]] || fail 'URL de verificação inválida.'
port=${DEPLOY_PORT:-22}
[[ "$port" =~ ^[0-9]{1,5}$ ]] || fail 'Porta SSH inválida.'
port=$((10#$port)); (( port > 0 && port <= 65535 )) || fail 'Porta SSH inválida.'
[[ -n "${DEPLOY_SSH_PRIVATE_KEY:-}" || -f "${DEPLOY_SSH_KEY_PATH:-}" ]] || fail 'Preencha DEPLOY_SSH_PRIVATE_KEY ou DEPLOY_SSH_KEY_PATH.'
# Aqui só validamos a configuração; o binário pertence ao servidor remoto.
php_bin=$(normalize_php_bin "${DEPLOY_PHP_BIN:-php}")
for flag in DEPLOY_RUN_MIGRATIONS DEPLOY_RESTART_QUEUE; do
  [[ -z "${!flag:-}" || "${!flag}" == true || "${!flag}" == false ]] || fail "$flag aceita true ou false."
done
keep=${DEPLOY_BACKUP_KEEP:-0}
[[ "$keep" =~ ^[0-9]{1,3}$ ]] || fail 'DEPLOY_BACKUP_KEEP aceita 0 a 999.'
for utility in tar sort uniq grep mktemp sha256sum wc cat rm sed; do command -v "$utility" >/dev/null || fail "Comando necessário: $utility"; done
temporary=$(mktemp -d)
remote_work=; connected=false
cleanup() {
  status=$?
  trap - EXIT
  if [[ "$connected" == true && -n "$remote_work" ]]; then
    # Uma desconexão pode deixar o comando remoto ainda terminando rollback.
    printf -v cleanup_command 'if test -f %q && test "$(cat %q)" = %q; then echo "Transferência ainda protegida pelo lock remoto; limpeza adiada." >&2; else rm -rf -- %q; fi' "$private/lock/transfer" "$private/lock/transfer" "$remote_work" "$remote_work"
    ssh "${options[@]}" -p "$port" "$target" "$cleanup_command" || echo 'Não foi possível limpar a transferência privada remota.' >&2
  fi
  rm -rf -- "$temporary"
  exit "$status"
}
trap cleanup EXIT
validate_artifact "$kind" "$artifact" "$temporary/manifest"
if [[ "${3:-}" == --check ]]; then
  echo 'Configuração e artefato válidos; nenhuma conexão ou publicação foi realizada.'
  exit 0
fi
for utility in ssh scp; do command -v "$utility" >/dev/null || fail "Comando necessário: $utility"; done
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$temporary/known_hosts"
key=${DEPLOY_SSH_KEY_PATH:-}
if [[ -n "${DEPLOY_SSH_PRIVATE_KEY:-}" ]]; then
  printf '%s\n' "$DEPLOY_SSH_PRIVATE_KEY" > "$temporary/key"
  key="$temporary/key"
fi
options=(-i "$key" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$temporary/known_hosts" -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=3)
target="$DEPLOY_USER@$DEPLOY_HOST"
private="/home/$DEPLOY_USER/.linea-deploy/$kind"
# Não aceita links na área privada, nem diretórios públicos como staging.
printf -v prepare 'set -eu; umask 077; command -v realpath >/dev/null; command -v mktemp >/dev/null; command -v mkdir >/dev/null; command -v chmod >/dev/null; test ! -L %q; test ! -L %q; mkdir -p -- %q; test "$(realpath -e -- %q)" = %q; chmod 700 -- %q; mktemp -d %q' "/home/$DEPLOY_USER/.linea-deploy" "$private" "$private" "$private" "$private" "$private" "$private/transfer.XXXXXX"
remote_work=$(ssh "${options[@]}" -p "$port" "$target" "$prepare")
[[ "$remote_work" =~ ^$private/transfer\.[a-zA-Z0-9]+$ ]] || fail 'Área temporária remota inválida.'
connected=true
scp "${options[@]}" -P "$port" "$artifact" "$target:$remote_work/artifact.tar.gz"
checksum=$(sha256sum "$artifact"); checksum=${checksum%% *}
printf -v arguments '%q ' "$kind" "$DEPLOY_PATH" "$remote_work/artifact.tar.gz" "$checksum" "$DEPLOY_HEALTHCHECK_URL" "$php_bin" "${DEPLOY_RUN_MIGRATIONS:-false}" "${DEPLOY_RESTART_QUEUE:-false}" "$keep"
# Nenhum script é instalado dentro da aplicação pública.
{ cat scripts/artifact.sh; cat scripts/deploy-direct.sh; } | ssh "${options[@]}" -p "$port" "$target" "bash -s -- $arguments"
echo "Publicação direta concluída: $kind."
