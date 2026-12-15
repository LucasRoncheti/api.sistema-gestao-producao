#!/usr/bin/env bash
# Executar no servidor apenas mediante decisão explícita de recuperação.
set -Eeuo pipefail
umask 077
source "$(dirname "$0")/artifact.sh"
backup=${1:?Uso: restore-backup.sh /home/usuario/.linea-deploy/tipo/backup-ID [php]}
php_bin=${2:-php}
for utility in realpath tar sha256sum mktemp mkdir cp mv rm rmdir cat chmod sort cmp stat; do command -v "$utility" >/dev/null || fail "Utilitário indisponível: $utility"; done
php_bin=$(normalize_php_bin "$php_bin")
[[ -d "$backup" && ! -L "$backup" && "$(realpath -e "$backup")" == "$backup" && -f "$backup/complete" ]] || fail 'Backup inválido ou incompleto.'
kind=$(cat "$backup/kind"); root=$(cat "$backup/destination")
[[ "$kind" == frontend || "$kind" == backend ]] || fail 'Tipo inválido.'
[[ "$kind" != backend ]] || verify_remote_php "$php_bin"
[[ "$backup" == "$HOME/.linea-deploy/$kind"/backup-* ]] || fail 'Backup fora da área privada.'
leaf=app-prod; [[ "$kind" != backend ]] || leaf=api-prod
[[ "$root" == "$HOME"/domains/*/public_html/"$leaf" && "$(realpath -e "$root")" == "$root" ]] || fail 'Destino inseguro.'
[[ "$(stat -c %d "$backup")" == "$(stat -c %d "$root")" ]] || fail 'Backup e destino precisam estar no mesmo filesystem.'
for manifest in existing added; do
  while IFS= read -r relative; do
    [[ "$relative" =~ ^[a-zA-Z0-9_.@+/-]+$ && "$relative" != /* && "/$relative/" != *'/../'* && "/$relative/" != *'/./'* ]] || fail 'Manifesto inseguro.'
    case "$relative" in .env*|storage/*|public/storage/*|public/uploads/*|.htaccess|public/.htaccess) fail 'Manifesto contém dados protegidos.' ;; esac
    # Nenhum componente existente pode redirecionar uma restauração.
    current="$root"
    IFS=/ read -ra parts <<< "$relative"
    for part in "${parts[@]}"; do current="$current/$part"; [[ ! -L "$current" ]] || fail 'Destino contém link.'; done
  done < "$backup/$manifest"
done
printf '%s  %s\n' "$(cat "$backup/files.sha256")" "$backup/files.tar" | sha256sum -c -
# O tar de backup contém somente os arquivos regulares declarados.
tar -tf "$backup/files.tar" | sort > "$backup/verify.names"
sort "$backup/existing" > "$backup/verify.existing"
cmp "$backup/verify.names" "$backup/verify.existing" || fail 'Conteúdo do backup difere do manifesto.'
while IFS= read -r entry; do [[ "${entry:0:1}" == - ]] || fail 'Backup contém links ou arquivos especiais.'; done < <(tar -tvf "$backup/files.tar")
lock="$HOME/.linea-deploy/$kind/lock"
mkdir "$lock" 2>/dev/null || fail 'Lock ocupado.'
maintenance=false; temporary=
finish() {
  status=$?; trap - EXIT INT TERM HUP; set +e
  [[ -z "$temporary" ]] || rm -f -- "$temporary"
  if [[ "$maintenance" == true ]]; then
    if ! "$php_bin" artisan up; then
      echo 'Falha em artisan up: limpando marcadores de manutenção criados por esta restauração.' >&2
      rm -f -- "$root/storage/framework/down" "$root/storage/framework/maintenance.php" || echo 'Manutenção exige intervenção manual.' >&2
      status=1
    fi
  fi
  rmdir "$lock" || status=1
  exit "$status"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP
cd "$root"
if [[ "$kind" == backend ]]; then
  [[ ! -f storage/framework/down ]] || fail 'Aplicação já estava em manutenção.'
  "$php_bin" -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); if (config("app.maintenance.driver", "file") !== "file" || $app->isDownForMaintenance()) { exit(1); }'
  maintenance=true; "$php_bin" artisan down --render='errors::503' --retry=60
fi
# Extração privada seguida de cópia dos arquivos declarados; nunca extrair sobre storage.
restore=$(mktemp -d "$backup/manual.XXXXXX")
tar -xf "$backup/files.tar" -C "$restore" --no-same-owner --same-permissions
while IFS= read -r relative; do
  [[ -f "$restore/$relative" && ! -L "$restore/$relative" ]] || fail 'Backup incompleto.'
  if [[ "$relative" == */* ]]; then (umask 022; mkdir -p -- "$root/${relative%/*}"); fi
  temporary=$(mktemp "$backup/copy.XXXXXX")
  cp -p -- "$restore/$relative" "$temporary"
  mv -f -- "$temporary" "$root/$relative"
  temporary=
done < "$backup/existing"
while IFS= read -r relative; do [[ ! -e "$root/$relative" ]] || rm -- "$root/$relative"; done < "$backup/added"
if [[ "$kind" == backend ]]; then
  for command in config:clear route:clear event:clear view:clear package:discover route:cache view:cache event:cache; do "$php_bin" artisan "$command"; done
fi
rm -rf -- "$restore"
echo 'Arquivos restaurados. Banco não foi revertido; verifique o healthcheck e a compatibilidade das migrations.'
