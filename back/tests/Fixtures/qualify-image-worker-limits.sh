#!/usr/bin/env bash
# Native child-side limits; timeout is an independent QA watchdog only.
set -euo pipefail
[[ "$(uname -s)" == Linux ]]
command -v timeout >/dev/null
command -v prlimit >/dev/null
umask 077
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
worker="$root/back/tests/Fixtures/qualify-image-worker-limits.php"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT
mkdir -m 0700 "$fixture/system"
php_bin="$(command -v php)"

run_child() {
    timeout --kill-after=2s 16s "$php_bin" -d memory_limit=-1 "$worker" "$fixture" "$1"
}

run_child normal
# Inherit a lower soft and a higher hard limit. The child must keep the
# lower limit, not raise it to its requested 512 MiB.
timeout --kill-after=2s 16s prlimit --as=402653184:805306368 -- \
    "$php_bin" -d memory_limit=-1 "$worker" "$fixture" inherited
run_child prior-alarm | grep -Fx QA_PRIOR_ALARM_REJECTED

for mode in memory cpu wall file; do
    set +e
    run_child "$mode" >"$fixture/$mode.log" 2>&1
    status=$?
    set -e
    cat "$fixture/$mode.log"
    grep -Fx "QA_WORKER_STARTED $mode" "$fixture/$mode.log"
    ! grep -Fx QA_UNEXPECTED_COMPLETION "$fixture/$mode.log"
    case "$mode" in
        memory) [[ "$status" == 1 || "$status" == 255 || "$status" == 134 || "$status" == 139 ]] ;;
        cpu) [[ "$status" == 137 || "$status" == 152 ]] ;;
        wall) [[ "$status" == 142 ]] ;;
        file)
            if [[ "$status" == 94 ]]; then
                grep -Fx QA_FILE_LIMIT_ENFORCED "$fixture/$mode.log"
            else
                [[ "$status" == 153 ]]
            fi
            [[ -f "$fixture/system/test-output" ]]
            [[ "$(stat -c %s "$fixture/system/test-output")" -le 1048576 ]]
            rm -- "$fixture/system/test-output"
            ;;
    esac
    # Actual lock-owning child has died. The permanent lock remains and
    # a new worker can obtain it, without a parent-side unlock or unlink.
    [[ -f "$fixture/system/documents-image-processing.lock" ]]
    run_child normal | grep -Fx QA_WORKER_COMPLETED
    printf 'QA native worker limit: %s status=%s; lock reacquired\n' "$mode" "$status"
done
