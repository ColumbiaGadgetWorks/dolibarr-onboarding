#!/usr/bin/env bash
# Runs the e2e scripts against a running sandbox, as CI does.
#
#   bash e2e-group.sh            all of them, one after another
#   bash e2e-group.sh money      one group (CI runs the groups side by side, each on a fresh sandbox)
#
# e2e.mjs runs first in every group: the other scripts build on what it leaves. Within a
# group the scripts keep the order they have in "all", and a script that says it runs
# "after" another one is in that one's group. A new e2e script goes in a group (pick the
# one whose CI job is quickest); the check below fails while one is in no group.
set -euo pipefail
cd "$(dirname "$0")"

declare -A groups=(
  [purchases]="e2e-purchase.mjs e2e-tab.mjs e2e-mailgate.mjs e2e-discord.mjs e2e-security.mjs"
  [trainings]="e2e-training.mjs e2e-spot.mjs e2e-vote.mjs e2e-filing.mjs e2e-freeclass.mjs e2e-vote-discord.mjs e2e-access.mjs e2e-authentik.mjs e2e-access-requests.mjs"
  [money]="e2e-paypal.mjs e2e-reconcile.mjs e2e-plaid.mjs e2e-venmo.mjs e2e-givebutter-bank.mjs"
)
all="e2e-purchase.mjs e2e-tab.mjs e2e-training.mjs e2e-spot.mjs e2e-vote.mjs e2e-mailgate.mjs e2e-discord.mjs e2e-paypal.mjs e2e-filing.mjs e2e-reconcile.mjs e2e-plaid.mjs e2e-venmo.mjs e2e-security.mjs e2e-freeclass.mjs e2e-vote-discord.mjs e2e-access.mjs e2e-givebutter-bank.mjs e2e-authentik.mjs e2e-access-requests.mjs"

# Every script in exactly one group, and in "all".
listed=$(printf '%s\n' ${groups[@]} | sort)
if [ "$(printf '%s\n' $listed | uniq -d)" ] || [ "$listed" != "$(printf '%s\n' $all | sort)" ] \
  || [ "$(printf '%s\n' e2e-*.mjs | sort)" != "$listed" ]; then
  echo "sandbox/e2e-group.sh: every e2e-*.mjs script must be in exactly one group and in \"all\"" >&2
  diff <(printf '%s\n' e2e-*.mjs | sort) <(echo "$listed") >&2 || true
  exit 1
fi

group=${1:-all}
if [ "$group" = all ]; then files=$all; else files=${groups[$group]:?unknown group: $group}; fi
# smoke-pages.sh ends every group; it skips a check of data left by a script that did not run.
export E2E_RAN="e2e.mjs $files"

summary=()
for f in e2e.mjs $files smoke-pages.sh; do
  printf '\n===== %s\n' "$f"
  start=$SECONDS
  status=0
  case $f in *.sh) bash "$f" || status=$? ;; *) node "$f" || status=$? ;; esac
  summary+=("$f $((SECONDS - start))s")
  if [ $status -ne 0 ]; then
    echo "::error title=$f failed::sandbox/$f failed (exit $status); its output is just above"
    exit $status
  fi
done
printf '%s\n' "${summary[@]}"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  { echo "| Script | Time |"; echo "|---|---|"; printf '| %s | %s |\n' $(printf '%s\n' "${summary[@]}"); } >> "$GITHUB_STEP_SUMMARY"
fi
