#!/usr/bin/env bash
# Linux CI only: actual unprivileged accounts, isolated temporary volume.
set -euo pipefail
[[ "$(uname -s)" == Linux && "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
php_bin="$(command -v php)"
writer=www-data
reader=nobody
[[ "$(id -u "$writer")" != "$(id -u "$reader")" ]]
[[ "$(id -u)" != "$(id -u "$writer")" && "$(id -u)" != "$(id -u "$reader")" ]]
sudo -n -u "$writer" -- true
sudo -n -u "$reader" -- true
fixture="$(mktemp -d /tmp/symsvel-documents-identities.XXXXXXXX)"
cleanup() {
    # Never recursively clean any real project volume.
    if [[ "$fixture" == /tmp/symsvel-documents-identities.* && -d "$fixture" ]]; then
        sudo -n rm -rf -- "$fixture"
    fi
}
trap cleanup EXIT
chmod 0711 "$fixture"
mkdir -p "$fixture/code/Storage"
chmod 0755 "$fixture/code" "$fixture/code/Storage"
cp "$root/back/src/DocumentVisibility.php" "$fixture/code/"
for name in StorageSpace StoragePathResolver StorageWriteResult StorageOperatorInterface LocalStorageOperator; do
    cp "$root/back/src/Storage/$name.php" "$fixture/code/Storage/"
done
cp "$root/back/tests/Fixtures/check-storage-identities.php" "$fixture/check.php"
chmod 0644 "$fixture/check.php" "$fixture/code/"*.php "$fixture/code/Storage/"*.php
volume="$fixture/storage"
# Reproduce the current native provisioning modes, initially owned by
# the installer. No recursive chmod/chown on any project files.
mkdir "$volume" "$volume/public" "$volume/private" "$volume/system"
chmod 0711 "$volume"
chmod 0755 "$volume/public"
chmod 0700 "$volume/private" "$volume/system"
run_as() {
    sudo -n -u "$1" -- "$php_bin" "$fixture/check.php" "$volume" "$2"
}
run_as "$writer" denied-writer
[[ -z "$(find "$volume" -type f -print -quit)" ]]
# Characterize the single-runtime-owner topology. This ownership assignment
# is fixture-only, not an installer or production permission repair.
sudo -n chown "$writer:$(id -gn "$writer")" "$volume" "$volume/public" "$volume/private" "$volume/system"
run_as "$writer" write
run_as "$reader" reader
# The separate deployment account has no privileged storage access either.
"$php_bin" "$fixture/check.php" "$volume" reader
run_as "$writer" recover
[[ -z "$(sudo -n find "$volume" -type f -print -quit)" ]]
printf '%s\n' 'Linux deployment, PHP writer, static reader and same-identity recovery boundaries qualified.'
