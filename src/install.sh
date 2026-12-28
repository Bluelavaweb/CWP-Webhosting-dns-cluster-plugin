#!/usr/bin/env bash
# DNS Cluster Connector installer for CWP. Dry-run unless --apply. Safe to run again (upgrades keep settings).
set -Eeuo pipefail

MODULE='cwp_dnscluster'
HERE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
LIB=/usr/local/lib/$MODULE
PHP=/usr/local/cwp/php71/bin/php
CRON=/etc/cron.d/$MODULE
AUTOUPDATE=/root/.cwp_autoupdate.sh
APPLY=0

for a in "$@"; do
  case $a in
    --apply) APPLY=1 ;;
    -h | --help) echo "usage: install.sh [--apply]   (dry-run unless --apply)"; exit 0 ;;
    *) echo "unknown option: $a" >&2; exit 1 ;;
  esac
done
run() { if ((APPLY)); then "$@"; else printf '+ %s\n' "$*"; fi; }
die() { echo "install: $*" >&2; exit 1; }

[[ -d /usr/local/cwpsrv/htdocs/resources/admin ]] || die "CWP admin files not found; is this a CWP server?"
((APPLY == 0 || EUID == 0)) || die "run as root"
[[ -x $PHP ]] || die "$PHP not found"
mods=$("$PHP" -m)
for m in curl json; do grep -qix "$m" <<<"$mods" || die "CWP's PHP has no $m extension"; done
for c in named-checkconf named-compilezone setsid; do command -v "$c" >/dev/null || die "$c not found (package bind or util-linux)"; done
for f in "$HERE/engine.php" "$HERE/cwp/modules/$MODULE.php" "$HERE/cwp/modules/$MODULE/lib.php" "$HERE/cwp/addons/ajax/ajax_$MODULE.php"; do
  "$PHP" -l "$f" >/dev/null || die "PHP check failed: $f"
done

run install -d -m 0755 -o root -g root -- "$LIB" "$LIB/cwp"
run cp -r -- "$HERE/cwp/." "$LIB/cwp/"
run install -m 0644 -o root -g root -- "$HERE/engine.php" "$LIB/engine.php"
run install -m 0755 -o root -g root -- "$HERE/fix-menu.sh" "$LIB/fix-menu"
run install -d -m 0700 -o root -g root -- "/etc/$MODULE" "/var/lib/$MODULE"
if ((APPLY)); then
  chown -R root:root "$LIB"
  cat >"$CRON" <<EOF
PATH=/usr/sbin:/usr/bin:/sbin:/bin
* * * * * root $PHP $LIB/engine.php sync >/dev/null 2>&1
17 3 * * * root $LIB/fix-menu --apply --quiet
EOF
  chmod 0644 "$CRON"
  printf '%s\n' "/var/log/$MODULE.log {" '  weekly' '  rotate 8' '  compress' '  missingok' '  notifempty' '}' >"/etc/logrotate.d/$MODULE"
  # CWP runs this file after each update, so the menu entry comes back if an update drops it.
  [[ -f $AUTOUPDATE ]] || { printf '#!/bin/bash\n' >"$AUTOUPDATE"; chmod 0700 "$AUTOUPDATE"; }
  if ! grep -qF -- "$LIB/fix-menu" "$AUTOUPDATE"; then printf '%s\n' "$LIB/fix-menu --apply --quiet || true  # $MODULE" >>"$AUTOUPDATE"; fi
  "$LIB/fix-menu" --apply
  # Upgrade: refresh our hooks, but only if the admin installed them before.
  if grep -rqsF 'cwp_dnscluster managed hook' /usr/local/cwpsrv/htdocs/resources/admin/hooks; then
    "$PHP" "$LIB/engine.php" hooks-install >/dev/null || echo "Could not refresh the hooks; open the Instant updates tab." >&2
  fi
  echo "Installed. In CWP admin, press Ctrl+F5 and open DNS Cluster Connector (index.php?module=$MODULE)."
else
  echo "+ write $CRON and /etc/logrotate.d/$MODULE"
  echo "+ add fix-menu to $AUTOUPDATE if missing"
  COPY="$HERE/cwp" bash "$HERE/fix-menu.sh"
  echo "(nothing changed; run again with --apply)"
fi
