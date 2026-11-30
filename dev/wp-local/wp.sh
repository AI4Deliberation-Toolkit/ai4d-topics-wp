#!/usr/bin/env bash
# Dev only: WP-CLI against the sandboxed local WordPress (dev/wp-local).
#
#   ./wp.sh plugin list
#   ./wp.sh eval 'echo get_option( "home" );'
#
# Runs the full sandbox check first (it stops the project on any failure),
# then `wp "$@"` in a one-off cli container on the internal network. The
# cli image is already local (the check fails otherwise), so nothing is pulled.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"
# The demo-only override of check-sandbox.sh never applies here.
unset SANDBOX_COMPOSE_FILE
# shellcheck source=lib-sandbox.sh
. "$HERE/lib-sandbox.sh"
PROJECT="$SANDBOX_PROJECT"

# </dev/null: the check's own docker calls must not eat stdin meant for wp.
"$HERE/check-sandbox.sh" all >&2 </dev/null

tty_flag=()
[ -t 0 ] || tty_flag=(-T)
exec docker compose -p "$PROJECT" --project-directory "$HERE" -f "$HERE/docker-compose.yml" \
    run --rm "${tty_flag[@]}" cli wp "$@"
