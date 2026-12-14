#!/usr/bin/env bash
# Disposable GitHub-hosted Linux CI only. Never upload a core or raw GDB output.
set -euo pipefail
original_umask="$(umask)"
umask 077

if [[ "$(uname -s)" != Linux || "${GITHUB_ACTIONS:-}" != true || "${RUNNER_ENVIRONMENT:-}" != github-hosted \
    || "${APP_ENV:-}" != testing || "${DB_CONNECTION:-}" != mysql || "${DB_HOST:-}" != 127.0.0.1 \
    || "${DB_PORT:-}" != 3306 || "${DB_DATABASE:-}" != kids_area_test || "${DB_USERNAME:-}" != kids_area_ci \
    || "${DB_URL+x}" != x || -n "$DB_URL" || "${1:-}" != php || "${2:-}" != artisan || "${3:-}" != test ]]; then
    echo 'NATIVE_CRASH_CAPTURE refused: expected guarded GitHub-hosted PHP test environment.'
    exit 1
fi

# Runner-only diagnostic utility, not an application dependency.
if ! command -v gdb >/dev/null 2>&1; then
    # Retry only runner package setup, not application commands or requests.
    # Treat an incomplete apt refresh as failure instead of using stale indexes.
    for attempt in 1 2 3; do
        if sudo -n apt-get -o Acquire::Retries=2 -o APT::Update::Error-Mode=any update -qq \
            && sudo -n apt-get -o Acquire::Retries=2 install -y --no-install-recommends gdb \
            && command -v gdb >/dev/null 2>&1; then
            break
        fi
        echo "NATIVE_CRASH_CAPTURE gdb_setup_attempt=$attempt failed."
        if [[ "$attempt" -lt 3 ]]; then
            sleep "$((attempt * 2))"
        fi
    done
    if ! command -v gdb >/dev/null 2>&1; then
        echo 'NATIVE_CRASH_CAPTURE required gdb setup failed.'
        exit 1
    fi
fi
php_bin="$(readlink -f "$(command -v php)")"
frames="$(pwd)/tests/Support/native-crash-frames.gdb"
test -r "$frames"
original_pattern="$(sysctl -n kernel.core_pattern)"
dir="$(mktemp -d /tmp/kids-php-core.XXXXXXXX)"
pattern_changed=0
cleanup() {
    local rc=$?
    trap - EXIT
    if [[ "$pattern_changed" == 1 ]]; then
        if ! sudo -n sysctl -w "kernel.core_pattern=$original_pattern" >/dev/null; then
            echo 'NATIVE_CRASH_CAPTURE core pattern restore failed.'
            rc=1
        fi
    fi
    # mktemp made this private directory. Delete all dumps and GDB output.
    if ! rm -rf -- "$dir"; then
        echo 'NATIVE_CRASH_CAPTURE private cleanup failed.'
        rc=1
    fi
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Bounded 768 MiB per core allows room for the original profile's 256 MiB
# JIT mapping plus cache and process memory. This is not a claim that the
# previous unknown frame was caused by truncation.
# Change and restore the pattern only on the disposable hosted runner.
ulimit -c 786432
pattern_changed=1
sudo -n sysctl -w "kernel.core_pattern=$dir/core.%e.%p.%s" >/dev/null
test "$(sysctl -n kernel.core_pattern)" = "$dir/core.%e.%p.%s"

emit_frames() {
    local core="$1" label="$2" status=0
    # No user init, auto-loaded scripts, network symbol retrieval, locals,
    # frame arguments or unfiltered GDB output in job logs.
    if timeout 45s env DEBUGINFOD_URLS='' gdb -nx -nh -q -batch \
        -iex 'set auto-load off' -iex 'set debuginfod enabled off' \
        -iex 'set print frame-arguments none' "$php_bin" "$core" \
        -x "$frames" > "$dir/gdb.private" 2>&1; then
        status=0
    else
        status=$?
    fi
    local core_bytes suspected_truncation=0 symbolized=0
    core_bytes="$(stat -c '%s' -- "$core")"
    if [[ "$core_bytes" -ge 805306368 ]] || grep -Eqi 'core file may be truncated|segment extending past end of file|core file is truncated' "$dir/gdb.private"; then
        suspected_truncation=1
    fi
    printf 'NATIVE_CRASH_CAPTURE label=%s debugger_status=%d core_bytes=%s possible_truncation=%d\n' "$label" "$status" "$core_bytes" "$suspected_truncation"
    grep -E '^KIDS_NATIVE_FRAME index=[0-9]+ function=[A-Za-z0-9_.:@+~-]+ module=[A-Za-z0-9_.:@+~-]+ source=[A-Za-z0-9_.:@+~-]+ line=[0-9]+$' "$dir/gdb.private" > "$dir/frames.private" || return 1
    cat "$dir/frames.private"
    if grep -Evq 'function=unknown module=unknown_or_main source=unknown line=0$' "$dir/frames.private"; then
        symbolized=1
    fi
    printf 'NATIVE_CRASH_CAPTURE label=%s recognizable_frames=%d\n' "$label" "$symbolized"
    [[ "$status" == 0 && "$symbolized" == 1 && "$suspected_truncation" == 0 ]]
}

# Prove capture with a deliberate signal in a separate no-INI PHP process.
# No application, database, payloads or request replay. Remove this core
# before running the real suite.
probe_pid="$(python3 - "$php_bin" <<'PY'
import signal
import subprocess
import sys

with subprocess.Popen(
    [sys.argv[1], "-n", "-r", 'echo "ready\n"; flush(); sleep(10);'],
    stdout=subprocess.PIPE,
    stderr=subprocess.DEVNULL,
) as child:
    if child.stdout.readline() != b"ready\n":
        child.kill()
        raise SystemExit("Native capture self-test could not start")
    child.send_signal(signal.SIGSEGV)
    if child.wait(timeout=30) != -signal.SIGSEGV:
        raise SystemExit("Native capture self-test signal mismatch")
    print(child.pid)
PY
)"
shopt -s nullglob
probe=( "$dir"/core.*."$probe_pid".11 )
if [[ "${#probe[@]}" != 1 || ! -s "${probe[0]}" ]]; then
    echo 'NATIVE_CRASH_CAPTURE self-test core missing.'
    exit 1
fi
emit_frames "${probe[0]}" self_test
rm -f -- "${probe[0]}" "$dir/gdb.private" "$dir/frames.private"
echo 'NATIVE_CRASH_CAPTURE self_test=passed'

# Preserve the real PHPUnit command/result; never retry a failed request.
test_status=0
# Preserve normal test file modes; the crash directory remains private.
(umask "$original_umask"; "$@") || test_status=$?
core_count=0
frame_failures=0
for core in "$dir"/core.*; do
    [[ -f "$core" && ! -L "$core" ]] || continue
    core_count=$((core_count + 1))
    name="${core##*/}"
    if [[ "$name" =~ ^core\.php[0-9.]*\.([0-9]+)\.([0-9]+)$ ]]; then
        printf 'NATIVE_CRASH_CAPTURE php_pid=%s signal=%s\n' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}"
        emit_frames "$core" actual_php || frame_failures=$((frame_failures + 1))
    else
        echo 'NATIVE_CRASH_CAPTURE non_php_or_unrecognized_core=present'
        frame_failures=$((frame_failures + 1))
    fi
    rm -f -- "$core" "$dir/gdb.private" "$dir/frames.private"
done
printf 'NATIVE_CRASH_RESULT test_exit=%d cores=%d frame_failures=%d\n' "$test_status" "$core_count" "$frame_failures"
if [[ "$test_status" != 0 ]]; then
    exit "$test_status"
fi
# Even an otherwise green suite must not hide a crashing native process.
if [[ "$core_count" != 0 || "$frame_failures" != 0 ]]; then
    exit 1
fi
