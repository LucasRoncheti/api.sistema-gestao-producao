#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
export LC_ALL=C
declare -F validate_artifact >/dev/null || source "$(dirname "$0")/artifact.sh"
kind=${1:?}; destination=${2:?}; archive=${3:?}; checksum=${4:?}; health=${5:?}
php_bin=${6:-php}; migrations=${7:-false}; queue=${8:-false}; keep=${9:-0}
[[ "$kind" == frontend || "$kind" == backend ]] || fail 'Tipo inválido.'
[[ "$checksum" =~ ^[a-f0-9]{64}$ && "$keep" =~ ^[0-9]{1,3}$ ]] || fail 'Checksum ou retenção inválidos.'
[[ "$health" =~ ^https://[^[:space:]]+$ ]] || fail 'URL inválida.'
php_bin=$(normalize_php_bin "$php_bin")
[[ "$migrations" == true || "$migrations" == false ]] || fail 'Flag de migrations inválida.'
[[ "$queue" == true || "$queue" == false ]] || fail 'Flag de queue inválida.'
for utility in realpath tar sha256sum curl mktemp mkdir cp mv rm rmdir sort uniq grep chmod date touch cat wc stat; do
  command -v "$utility" >/dev/null || fail "Utilitário indisponível: $utility"
done
[[ "$kind" != backend ]] || verify_remote_php "$php_bin"
root=$(realpath -e -- "$destination")
leaf=app-prod; [[ "$kind" != backend ]] || leaf=api-prod
[[ "$root" == "$destination" && -d "$root" && ! -L "$root" && "$root" == "$HOME"/domains/*/public_html/"$leaf" ]] || fail 'Destino inexistente, simbólico ou inseguro.'
private="$HOME/.linea-deploy/$kind"
[[ "$(realpath -e -- "$private")" == "$private" && "$private" != "$root"/* ]] || fail 'Área privada inválida.'
[[ "$(stat -c %d "$private")" == "$(stat -c %d "$root")" ]] || fail 'Área privada e aplicação devem estar no mesmo filesystem para renomear arquivos completos.'
work=${archive%/*}
[[ "$work" == "$private"/transfer.* && "$(realpath -e -- "$work")" == "$work" && "$archive" == "$work/artifact.tar.gz" && ! -L "$archive" ]] || fail 'Transferência fora da área privada.'
lock="$private/lock"
mkdir "$lock" 2>/dev/null || fail 'Outro deploy está em execução; lock ocupado.'
backup=; modified=false; maintenance=false; migration_started=false; success=false
safe_target() {
  local relative=$1 part current="$root"
  IFS=/ read -ra parts <<< "$relative"
  for part in "${parts[@]}"; do
    current="$current/$part"
    [[ ! -L "$current" ]] || return 1
    [[ ! -e "$current" || "$current" == "$root/$relative" || -d "$current" ]] || return 1
  done
  [[ ! -e "$current" || -f "$current" ]]
}
copy_file() {
  local source=$1 relative=$2 temporary
  safe_target "$relative" || return 1
  if [[ "$relative" == */* ]]; then (umask 022; mkdir -p -- "${root}/${relative%/*}") || return 1; fi
  temporary=$(mktemp "$work/copy.XXXXXX") || return 1
  if ! cp -p -- "$source" "$temporary"; then rm -f -- "$temporary"; return 1; fi
  if [[ -f "$root/$relative" ]]; then
    if ! chmod --reference="$root/$relative" "$temporary"; then rm -f -- "$temporary"; return 1; fi
  fi
  if ! mv -f -- "$temporary" "$root/$relative"; then rm -f -- "$temporary"; return 1; fi
}
cache_app() {
  local command relative
  # Manifestos da versão anterior podem referenciar pacotes removidos do vendor.
  for relative in bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php bootstrap/cache/packages.php bootstrap/cache/services.php; do
    safe_target "$relative" || return 1
    [[ ! -f "$root/$relative" ]] || rm -- "$root/$relative" || return 1
  done
  # AuthController lê env(SESSION_DOMAIN) fora de config; config:cache quebraria esse fluxo.
  for command in view:clear package:discover route:cache view:cache event:cache; do
    "$php_bin" artisan "$command" || return 1
  done
}
restore_files() {
  local relative
  printf '%s  %s\n' "$(cat "$backup/files.sha256")" "$backup/files.tar" | sha256sum -c - >/dev/null || return 1
  mkdir -p "$backup/restore" || return 1
  tar -xf "$backup/files.tar" -C "$backup/restore" --no-same-owner --same-permissions || return 1
  while IFS= read -r relative; do
    copy_file "$backup/restore/$relative" "$relative" || return 1
  done < "$backup/existing"
  while IFS= read -r relative; do
    safe_target "$relative" || return 1
    [[ ! -e "$root/$relative" ]] || rm -- "$root/$relative" || return 1
  done < "$backup/added"
  [[ "$kind" != backend ]] || cache_app || return 1
}
finish() {
  local status=$? restored=false
  trap - EXIT INT TERM HUP
  set +e
  if [[ "$success" != true && "$modified" == true ]]; then
    echo 'Publicação falhou; tentando restaurar arquivos anteriores.' >&2
    if restore_files; then restored=true; echo 'Arquivos anteriores restaurados; banco não foi revertido.' >&2
    else echo "RESTAURAÇÃO FALHOU. Backup para recuperação manual: $backup" >&2; fi
  fi
  if [[ "$maintenance" == true ]]; then
    if ! "$php_bin" artisan up; then
      echo 'Falha no artisan up; removendo somente marcadores de manutenção criados por este deploy (driver file).' >&2
      rm -f -- "$root/storage/framework/down" "$root/storage/framework/maintenance.php" || echo 'Falha ao remover manutenção: intervenção manual necessária.' >&2
      status=1
    fi
  fi
  if [[ "$success" != true && "$migration_started" == true ]]; then echo 'Migrations foram iniciadas: o estado do banco exige avaliação; nenhum rollback de banco foi executado.' >&2; fi
  if [[ "$restored" == true ]]; then
    if healthcheck; then echo 'Healthcheck após restauração aprovado.' >&2
    else echo 'Arquivos restaurados, mas o healthcheck continua falhando.' >&2; fi
  fi
  rm -rf -- "$work"
  rm -f -- "$lock/transfer"
  rmdir "$lock" || status=1
  exit "$status"
}
healthcheck() {
  local attempt code
  for attempt in 1 2 3; do
    code=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --connect-timeout 5 --max-time 20 "$health") || code=000
    [[ "$code" =~ ^2[0-9][0-9]$ ]] && return 0
    printf 'Healthcheck falhou (tentativa %s, HTTP %s).\n' "$attempt" "$code" >&2
  done
  return 1
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP
printf '%s\n' "$work" > "$lock/transfer"
printf '%s  %s\n' "$checksum" "$archive" | sha256sum -c - >/dev/null || fail 'Falha na verificação SHA-256.'
validate_artifact "$kind" "$archive" "$work/manifest"
mkdir "$work/payload"
tar -xzf "$archive" -C "$work/payload" --no-same-owner --same-permissions
: > "$work/managed"
while IFS= read -r relative; do
  [[ -f "$work/payload/$relative" ]] || continue
  [[ "$relative" != .htaccess && "$relative" != public/.htaccess ]] || continue
  safe_target "$relative" || fail 'Destino de arquivo contém link ou tipo incompatível.'
  printf '%s\n' "$relative" >> "$work/managed"
done < "$work/manifest"
if [[ "$kind" == backend ]]; then
  [[ -f "$root/.env" && -d "$root/storage" && -d "$root/bootstrap/cache" ]] || fail 'Instalação Laravel persistente incompleta.'
  [[ ! -f "$root/storage/framework/down" ]] || fail 'Aplicação já está em manutenção; deploy cancelado.'
  (cd "$root"; "$php_bin" -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); if (config("app.maintenance.driver", "file") !== "file" || $app->isDownForMaintenance()) { fwrite(STDERR, "Deploy exige driver de manutenção file e aplicação fora de manutenção.\n"); exit(1); }')
  for relative in bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php bootstrap/cache/packages.php bootstrap/cache/services.php; do
    safe_target "$relative" || fail 'Cache contém link inseguro.'
    printf '%s\n' "$relative" >> "$work/managed"
  done
fi
sort -u "$work/managed" -o "$work/managed"
backup=$(mktemp -d "$private/backup-$(date -u +%Y%m%d%H%M%S)-XXXXXX")
printf '%s\n' "$root" > "$backup/destination"
printf '%s\n' "$kind" > "$backup/kind"
: > "$backup/existing"; : > "$backup/added"
while IFS= read -r relative; do
  if [[ -f "$root/$relative" ]]; then printf '%s\n' "$relative" >> "$backup/existing"
  else printf '%s\n' "$relative" >> "$backup/added"; fi
done < "$work/managed"
tar -cf "$backup/files.tar" -C "$root" -T "$backup/existing" || fail 'Backup falhou; publicação interrompida.'
tar -df "$backup/files.tar" -C "$root" || fail 'Verificação do backup falhou.'
hash=$(sha256sum "$backup/files.tar"); printf '%s\n' "${hash%% *}" > "$backup/files.sha256"
touch "$backup/complete"
cd "$root"
if [[ "$kind" == backend ]]; then
  maintenance=true
  "$php_bin" artisan down --render='errors::503' --retry=60
fi
modified=true
# Assets/demais arquivos primeiro; entrada HTML depois; service worker por último.
for phase in files html worker; do
  while IFS= read -r relative; do
    [[ -f "$work/payload/$relative" ]] || continue
    case "$relative" in index.html) category=html ;; sw.js|registerSW.js) category=worker ;; *) category=files ;; esac
    [[ "$category" != "$phase" ]] || copy_file "$work/payload/$relative" "$relative"
  done < "$work/managed"
done
if [[ "$kind" == backend ]]; then
  cache_app
  if [[ "$migrations" == true ]]; then migration_started=true; "$php_bin" artisan migrate --force; fi
  if [[ "$queue" == true ]]; then "$php_bin" artisan queue:restart; fi
  "$php_bin" artisan up
  maintenance=false
fi
healthcheck || fail 'Healthcheck reprovado.'
success=true
printf 'Deploy direto aprovado. Backup: %s\n' "$backup"
# Zero significa retenção manual. A primeira publicação nunca remove backups.
if (( 10#$keep > 0 )); then
  previous=()
  for candidate in "$private"/backup-*; do
    [[ "$candidate" != "$backup" && -d "$candidate" && ! -L "$candidate" && -f "$candidate/complete" && ! -L "$candidate/complete" ]] || continue
    [[ "$(cat "$candidate/destination")" == "$root" ]] || continue
    previous+=("$candidate")
  done
  if [[ -f "$private/initialized" ]]; then
    remove_count=$(( ${#previous[@]} + 1 - 10#$keep ))
    for (( i=0; i<remove_count; i++ )); do rm -rf -- "${previous[i]}"; done
  fi
fi
touch "$private/initialized"
