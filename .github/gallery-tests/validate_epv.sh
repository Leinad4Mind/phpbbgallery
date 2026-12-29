#!/bin/bash
set -euo pipefail

# Tests can pass an interpreter and a fixture on a non-executable temporary volume.
if (( $# == 0 )); then
    set -- phpBB/vendor/bin/EPV.php
fi

# EPV expects a root containing vendor/package. Its exit code only covers fatal errors.
failed=0
for module in core exif acpcleanup acpimport; do
    root="$RUNNER_TEMP/epv-$module"
    mkdir -p "$root/phpbbgallery"
    cp -R "phpBB/ext/phpbbgallery/$module" "$root/phpbbgallery/"
    if ! "$@" run --dir="$root/" 2>&1 |
        sed -E 's/\x1B\[[0-9;]*m//g' | tee "$root.log" ||
        ! grep -Exq 'PASSED: +Fatal: 0, Error: 0, Warning: 0, Notice: [0-9]+ *' "$root.log" ||
        grep -Eq 'Validation: FAILED|(Fatal|Error|Warning): +[1-9]' "$root.log"; then
        echo "::error::EPV failed for $module"
        failed=1
    fi
done
exit "$failed"
