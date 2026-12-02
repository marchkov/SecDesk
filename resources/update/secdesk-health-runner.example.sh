#!/bin/bash
# Example host-installed health-check runner (preferred over unrestricted sudo).
#
# Install once as root (outside the web tree), then set:
#   update.health_check_runner = '/usr/local/libexec/secdesk-health-runner'
#
# This script alone cannot switch UID. Use either:
#   A) the setuid C helper (secdesk-health-runner.c), or
#   B) a narrowly scoped sudoers rule that only allows this wrapper to run
#      php against privileged_root/tools/health-check.php as the runtime user.
#
# Invocation from SecDesk:
#   runner <php> <health-check.php> <root> <version> <schema> <runtimeUser>
set -euo pipefail

PHP=${1:?php binary required}
SCRIPT=${2:?health-check script required}
ROOT=${3:?project root required}
VERSION=${4:?version required}
SCHEMA=${5:?schema version required}
RUNTIME=${6:?runtime user required}

case "$SCRIPT" in
  */tools/health-check.php) ;;
  *)
    echo "refusing unexpected health-check script: $SCRIPT" >&2
    exit 1
    ;;
esac

if [[ "$SCRIPT" == *'/storage/'* ]]; then
  echo "refusing storage-hosted health-check script" >&2
  exit 1
fi

# Prefer setpriv when this binary holds cap_setuid,cap_setgid (root install).
if command -v setpriv >/dev/null 2>&1 && setpriv --help 2>&1 | grep -q -- '--reuid'; then
  if setpriv --reuid="$RUNTIME" --regid="$RUNTIME" --init-groups -- \
      "$PHP" "$SCRIPT" "$ROOT" "$VERSION" "$SCHEMA" "$RUNTIME"
  then
    exit 0
  fi
fi

# Optional host policy: allow only this wrapper via sudoers, e.g.
#   secdesk-deploy ALL=(root) NOPASSWD: /usr/local/libexec/secdesk-health-runner
# with the wrapper itself using a second tightly scoped rule — or replace this
# branch with a setuid binary from secdesk-health-runner.c.
echo "secdesk-health-runner: cannot switch to ${RUNTIME}; install setuid helper or setpriv caps" >&2
exit 1
