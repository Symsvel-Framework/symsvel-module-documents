#!/usr/bin/env bash
# Linux-only empirical qualification. No production service or installer.
set -euo pipefail
[[ "$(uname -s)" == Linux ]]
command -v prlimit >/dev/null
command -v timeout >/dev/null
umask 077
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
worker="$root/back/tests/Fixtures/qualify-image-codecs.php"
php_bin="$(command -v php)"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT
report="$fixture/measurements.jsonl"

# Hard address-space, CPU, per-file size and wall-clock limits for each child.
# Address space is not RSS and does not cap the sum of concurrent processes.
run_bounded() {
    timeout --kill-after=3s 60s prlimit --as=1073741824 --cpu=35:40 --fsize=134217728 --core=0 -- \
        "$php_bin" -d memory_limit=768M "$worker" "$@"
}
run_bounded inventory
run_case() {
    local mime="$1" width="$2" height="$3" name source output
    name="${mime#image/}"
    source="$fixture/$name.input"
    output="$fixture/$name.outputs"
    mkdir "$output"
    run_bounded generate "$mime" "$source" "$width" "$height"
    run_bounded measure "$mime" "$source" "$width" "$height" "$output" | tee -a "$report"
    [[ -z "$(find "$output" -type f -print -quit)" ]]
    rm -- "$source"
}
run_case image/jpeg 6000 6000
run_case image/png 4000 3000
run_case image/webp 3000 2000
run_case image/gif 1600 1200
if "$php_bin" -r 'exit(!function_exists("imageavif") || !function_exists("imagecreatefromavif") || !(gd_info()["AVIF Support"] ?? false) ? 1 : 0);'; then
    run_case image/avif 800 600
fi

# Deliberate negative controls: verify the child started and the native
# limit actually prevents successful completion. Do not weaken parent limits.
set +e
timeout --kill-after=2s 10s prlimit --as=536870912 --core=0 -- \
    "$php_bin" -d memory_limit=-1 "$worker" memory-negative >"$fixture/memory.log" 2>&1
memory_status=$?
timeout --kill-after=2s 1s prlimit --core=0 -- \
    "$php_bin" "$worker" wall-negative >"$fixture/wall.log" 2>&1
wall_status=$?
timeout --kill-after=2s 10s prlimit --cpu=1:2 --core=0 -- \
    "$php_bin" "$worker" cpu-negative >"$fixture/cpu.log" 2>&1
cpu_status=$?
set -e
grep -qx QA_MEMORY_STARTED "$fixture/memory.log"
grep -qx QA_WALL_STARTED "$fixture/wall.log"
grep -qx QA_CPU_STARTED "$fixture/cpu.log"
[[ "$memory_status" != 0 && "$memory_status" != 124 && "$memory_status" != 125 && "$memory_status" != 126 && "$memory_status" != 127 && "$memory_status" != 137 ]]
[[ "$wall_status" == 124 ]]
[[ "$cpu_status" == 152 || "$cpu_status" == 137 ]]
printf 'QA negative controls: memory=%s wall=%s cpu=%s\n' "$memory_status" "$wall_status" "$cpu_status"
if [[ $# == 1 ]]; then
    cp -- "$report" "$1"
fi
