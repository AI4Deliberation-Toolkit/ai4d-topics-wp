#!/usr/bin/env bash
# Dev only: start the sandboxed local WordPress (dev/wp-local), check the
# sandbox, and install a fresh WordPress if none is installed yet.
#
#   ./setup.sh [--pull]
#
#   --pull  pull the pinned images first and print their digests. This is the
#           only internet use, and it happens before anything starts. Without
#           it nothing is ever pulled: the config check fails if an image is
#           missing, `up` runs with --pull never, and `run` (whose --pull flag
#           this Compose version lacks) only starts images already present.
#
# Order: config check -> up -> live check -> install (if needed) -> full check.
# Any failed check stops the whole project (check-sandbox.sh fails closed).
#
# The admin password is generated here into .admin-password (mode 600,
# gitignored) and set from stdin inside PHP (wp_set_password); it never
# appears on a command line or on stdout.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
cd "$HERE"
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"
PROJECT=ai4d-wp-sandbox
dc() { docker compose -p "$PROJECT" --project-directory "$HERE" -f "$HERE/docker-compose.yml" "$@"; }

# Fail closed here too (e.g. `up` failing half way): stop the project.
on_exit() {
    local rc=$?
    if [ "$rc" -ne 0 ]; then
        ids="$(docker ps -q --filter "label=com.docker.compose.project=$PROJECT" 2>/dev/null || true)"
        # shellcheck disable=SC2086
        [ -z "$ids" ] || docker stop $ids >/dev/null 2>&1 || true
        echo "setup.sh failed: project $PROJECT stopped (volumes kept)." >&2
    fi
    exit "$rc"
}
trap on_exit EXIT

if [ "${1:-}" = "--pull" ]; then
    dc --profile cli pull
    for image in $(dc --profile cli config --images | sort -u); do
        docker image inspect -f "pulled $image {{index .RepoDigests 0}}" "$image"
    done
elif [ -n "${1:-}" ]; then
    echo "usage: $0 [--pull]" >&2
    exit 2
fi

./check-sandbox.sh config
dc up -d --wait --pull never db wordpress fake-toolkit front
./check-sandbox.sh live --allow-uninstalled

if dc run --rm -T cli wp core is-installed >/dev/null 2>&1; then
    echo "WordPress is already installed (admin password: $HERE/.admin-password)."
else
    ( umask 077 && head -c 18 /dev/urandom | base64 | tr -d '/+=\n' > .admin-password )
    chmod 600 .admin-password
    # Install with WP-CLI's own throwaway password (its "Admin password:" line
    # is dropped), then set ours from stdin inside PHP: no command line, no echo.
    dc run --rm -T cli wp core install \
        --url=http://localhost:8080 \
        --title='AI4D local sandbox' \
        --admin_user=admin \
        --admin_email=admin@example.invalid \
        --skip-email 2>&1 | grep -v '^Admin password:' || true
    dc run --rm -T cli wp core is-installed || { echo "wp core install failed" >&2; exit 1; }
    dc run --rm -T cli wp eval '
        $password = trim( (string) file_get_contents( "php://stdin" ) );
        $user     = get_user_by( "login", "admin" );
        if ( $password === "" || ! $user ) { fwrite( STDERR, "could not set the admin password\n" ); exit( 1 ); }
        wp_set_password( $password, $user->ID );
        echo wp_check_password( $password, get_user_by( "id", $user->ID )->user_pass ) ? "Admin password set.\n" : "";
    ' < .admin-password | grep -q '^Admin password set\.$' || { echo "setting the admin password failed" >&2; exit 1; }
    echo "Admin login: http://localhost:8080/wp-admin  user: admin  password: in $HERE/.admin-password (mode 600)"
fi

# Again, in full: now the WordPress HTTP-API probe is required.
./check-sandbox.sh all
