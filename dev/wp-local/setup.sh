#!/usr/bin/env bash
# Dev only: start the sandboxed local WordPress (dev/wp-local), check the
# sandbox, and install a fresh WordPress if none is installed yet.
#
# Pull the images first (`docker compose pull`): that is the only internet
# use, and it happens before anything starts. The admin password is generated
# here, printed once, and stored nowhere else.
set -euo pipefail

cd "$(dirname "$0")"
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"

docker compose up -d --wait db wordpress fake-toolkit front

# The sandbox check comes before anything else touches the site.
./check-sandbox.sh

if docker compose run --rm -T cli wp core is-installed >/dev/null 2>&1; then
    echo "WordPress is already installed (admin password as printed at install)."
else
    password="$(head -c 18 /dev/urandom | base64 | tr -d '/+=' )"
    docker compose run --rm -T cli wp core install \
        --url=http://localhost:8080 \
        --title='AI4D local sandbox' \
        --admin_user=admin \
        --admin_password="$password" \
        --admin_email=admin@example.invalid \
        --skip-email
    echo
    echo "Admin login: http://localhost:8080/wp-admin  user: admin  password: $password"
    echo "(printed once; not stored)"
    echo
    # Again, now that WordPress's own HTTP block can be checked too.
    ./check-sandbox.sh
fi
