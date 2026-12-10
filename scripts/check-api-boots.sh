#!/usr/bin/env bash
# Boots a commit of this API in a temp folder and requires /api/v1/health to answer.
# Catches bootstrap errors that `php -l` and unit tests miss (e.g. routes registered
# after `return $router;`, which took production down on 2026-12-10), and routes
# that never register because they sit inside another route's handler (case 59 404).
#
# Usage: scripts/check-api-boots.sh [commit]   (default HEAD)
# Installed as .git/hooks/pre-push so every push of a commit runs it.
set -euo pipefail

repo="$(git rev-parse --show-toplevel)"
commit="${1:-HEAD}"
work="$(mktemp -d)"
log="$work/server.log"
pid=""
cleanup() {
  if [[ -n "$pid" ]]; then kill "$pid" >/dev/null 2>&1 || true; wait "$pid" 2>/dev/null || true; fi
  rm -rf "$work"
}
trap cleanup EXIT

git -C "$repo" archive "$commit" | tar -x -C "$work"
if [[ -f "$repo/.env" ]]; then
  cp "$repo/.env" "$work/.env"
elif [[ -f "$work/.env.example" ]]; then
  cp "$work/.env.example" "$work/.env"
fi

bad=0
while IFS= read -r -d '' file; do
  if ! out="$(php -l "$file" 2>&1)"; then
    echo "$out" >&2
    bad=1
  fi
done < <(find "$work/src" "$work/public" "$work/scripts" -name '*.php' -print0)
if [[ "$bad" != "0" ]]; then
  echo "BLOCKED: PHP syntax errors in $commit" >&2
  exit 1
fi

if ! php "$repo/scripts/check-routes-registered.php" "$work"; then
  echo "BLOCKED: $commit has routes that never register (see above)." >&2
  exit 1
fi

port=18199
while (echo >"/dev/tcp/127.0.0.1/$port") >/dev/null 2>&1; do port=$((port + 1)); done
php -S "127.0.0.1:${port}" -t "$work/public" "$work/public/index.php" >"$log" 2>&1 &
pid=$!

body=""
for _ in $(seq 1 20); do
  sleep 0.5
  body="$(curl -s -m 5 "http://127.0.0.1:${port}/api/v1/health" || true)"
  [[ "$body" == *'"ok":true'* ]] && break
done

if [[ "$body" != *'"ok":true'* ]] || grep -qi "fatal error" "$log"; then
  echo "BLOCKED: API at $commit does not boot (/api/v1/health failed)." >&2
  grep -i -m 5 "fatal\|error" "$log" >&2 || tail -5 "$log" >&2
  exit 1
fi
echo "API boot check passed for $(git -C "$repo" rev-parse --short "$commit")."
