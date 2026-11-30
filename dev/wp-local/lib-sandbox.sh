# Dev only: shared by check-sandbox.sh and setup.sh (sourced, not run).
# shellcheck shell=bash

SANDBOX_PROJECT=ai4d-wp-sandbox

# The containers of the project, one id per line. Fails (non-zero) if docker
# ps itself fails, so "can't tell" is never read as "nothing running".
sandbox_running_ids() {
    docker ps -q --filter "label=com.docker.compose.project=$SANDBOX_PROJECT"
}

# Stops every container of the project (volumes kept) and verifies it. Says
# loudly when it can't list them or when any is still running afterwards.
sandbox_stop_project() {
    local ids left
    if ! ids="$(sandbox_running_ids 2>&1)"; then
        echo "SANDBOX: COULD NOT LIST the containers of project $SANDBOX_PROJECT (docker ps failed: $ids)." >&2
        echo "SANDBOX: STOP THEM BY HAND: docker ps --filter label=com.docker.compose.project=$SANDBOX_PROJECT" >&2
        return 1
    fi
    if [ -z "$ids" ]; then
        echo "SANDBOX: no container of project $SANDBOX_PROJECT is running." >&2
        return 0
    fi
    # shellcheck disable=SC2086
    docker stop $ids >/dev/null 2>&1 || true
    if ! left="$(sandbox_running_ids 2>&1)"; then
        echo "SANDBOX: COULD NOT VERIFY the stop of project $SANDBOX_PROJECT (docker ps failed: $left)." >&2
        echo "SANDBOX: CHECK BY HAND: docker ps --filter label=com.docker.compose.project=$SANDBOX_PROJECT" >&2
        return 1
    fi
    if [ -n "$left" ]; then
        echo "SANDBOX: COULD NOT STOP: $(echo $left) (project $SANDBOX_PROJECT). Stop them by hand." >&2
        return 1
    fi
    echo "SANDBOX: stopped every container of project $SANDBOX_PROJECT (volumes kept)." >&2
}
