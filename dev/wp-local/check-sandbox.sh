#!/usr/bin/env bash
# Dev only: proves the local WordPress (dev/wp-local) has no route out.
# Must pass before every use of the stack; setup.sh and wp.sh run it first.
#
#   ./check-sandbox.sh [config|live|all] [--allow-uninstalled]
#
#   config  needs no running container: the compose configuration (networks,
#           ports, DNS, no host-level privileges) and the images being present
#           locally (so nothing is pulled implicitly). setup.sh runs it before
#           `up`.
#   live    needs the stack up: the images again (it runs `run cli`), the
#           live network and containers, then probes
#           from inside them (DNS, raw UDP DNS, TCP to a name and to a raw IP,
#           raw PHP curl), the fake toolkit answering, and WordPress's own HTTP
#           block. Also probes the host's listening ports through the sandbox
#           gateway and WARNs (does not fail) if one answers.
#   all     both (the default).
#
#   --allow-uninstalled  only for setup.sh's run before `wp core install`: the
#           WordPress HTTP-API probe may be skipped when WordPress is not
#           installed yet (the database must still answer). Without it the
#           probe is required.
#
# FAILS CLOSED: on any failure (or any unexpected error) it stops every
# container of the project (volumes kept), so a site with a route out never
# stays reachable. The stop is verified; if docker can't list or stop them it
# says so loudly (lib-sandbox.sh).
#
# SANDBOX_COMPOSE_FILE (default docker-compose.yml next to this script) points
# the check at another compose file; it exists only to demonstrate failures by
# running this script directly. setup.sh and wp.sh unset it.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
cd "$HERE"
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"

# shellcheck source=lib-sandbox.sh
. "$HERE/lib-sandbox.sh"
PROJECT="$SANDBOX_PROJECT"
NETWORK="${PROJECT}_sandbox"
COMPOSE_FILE_PATH="${SANDBOX_COMPOSE_FILE:-$HERE/docker-compose.yml}"
OUTSIDE_NAME=example.com
OUTSIDE_IP=1.1.1.1
TIMEOUT=3

PHASE=all
ALLOW_UNINSTALLED=0
for arg in "$@"; do
    case "$arg" in
        config|live|all) PHASE="$arg" ;;
        --allow-uninstalled) ALLOW_UNINSTALLED=1 ;;
        *) echo "usage: $0 [config|live|all] [--allow-uninstalled]" >&2; exit 2 ;;
    esac
done

# Any non-zero exit (a failed check, an unexpected error, Ctrl-C) stops the project.
on_exit() {
    local rc=$?
    if [ "$rc" -ne 0 ]; then
        sandbox_stop_project || true
    fi
    exit "$rc"
}
trap on_exit EXIT

fail() { echo "SANDBOX CHECK FAILED: $*" >&2; exit 1; }
ok()   { echo "ok   $*"; }
warn() { echo "WARN $*"; }

# The project name is pinned, so COMPOSE_PROJECT_NAME can't point elsewhere.
dc() { docker compose -p "$PROJECT" --project-directory "$HERE" -f "$COMPOSE_FILE_PATH" "$@"; }

# The resolved configuration (cli profile included); a compose error is a FAIL
# with its own message, never a parse error further down.
config_json() {
    local out
    out="$(dc --profile cli config --format json)" \
        || fail "docker compose config rejects $COMPOSE_FILE_PATH (see above)"
    printf '%s' "$out"
}

# --- config phase (no containers needed) -----------------------------------

check_config() {
    # Every service, including the cli (profile cli, run on demand): only front
    # may be on another network or publish a port; nobody gets host-level powers.
    local cfg
    cfg="$(config_json)" || exit 1
    python3 -c '
import json, sys
cfg = json.load(sys.stdin)
bad = []
forbidden = ("privileged", "cap_add", "sysctls", "extra_hosts", "devices",
             "network_mode", "pid", "ipc", "security_opt", "userns_mode",
             "cgroup_parent")
for name, svc in cfg["services"].items():
    nets = sorted((svc.get("networks") or {}).keys())
    ports = svc.get("ports") or []
    for key in forbidden:
        if svc.get(key):
            bad.append("%s sets %s" % (name, key))
    for vol in svc.get("volumes") or []:
        ends = [str(vol.get(k) or "").rstrip("/") for k in ("source", "target")]
        if any(e.endswith("docker.sock") for e in ends):
            bad.append("%s mounts the Docker socket (%s -> %s)" % (name, vol.get("source"), vol.get("target")))
    if name == "front":
        if nets != ["front", "sandbox"]:
            bad.append("front is on %s" % nets)
        if len(ports) != 1:
            bad.append("front publishes %d ports, expected 1" % len(ports))
        for p in ports:
            if p.get("host_ip") != "127.0.0.1" or str(p.get("published")) != "8080":
                bad.append("front publishes %s" % p)
    else:
        if nets != ["sandbox"]:
            bad.append("%s is on %s" % (name, nets))
        if ports:
            bad.append("%s publishes %s" % (name, ports))
        if svc.get("dns") != ["127.0.0.1"]:
            bad.append("%s does not set dns: [127.0.0.1]" % name)
for needed in ("db", "wordpress", "cli", "fake-toolkit", "front"):
    if needed not in cfg["services"]:
        bad.append("service %s is missing" % needed)
if not (cfg.get("networks", {}).get("sandbox") or {}).get("internal"):
    bad.append("the sandbox network is not internal")
if bad:
    print("\n".join(bad)); sys.exit(1)
' <<<"$cfg" || fail "the compose configuration breaks the sandbox (see above)"
    ok "configuration: only front leaves the internal network, publishing 127.0.0.1:8080 only; no host-level privileges"
}

# Images must already be local, so `up --pull never` and `run` never pull.
# Exactly one non-empty image per expected service, so it can't pass vacuously.
# Runs in both phases (the live phase calls `run cli`).
check_images() {
    local cfg pairs images missing="" image
    cfg="$(config_json)" || exit 1
    pairs="$(python3 -c '
import json, sys
cfg = json.load(sys.stdin)
expected = {"db", "wordpress", "cli", "fake-toolkit", "front"}
services = cfg.get("services") or {}
if set(services) != expected:
    print("services are %s, expected %s" % (sorted(services), sorted(expected))); sys.exit(1)
for name in sorted(services):
    image = (services[name].get("image") or "").strip()
    if not image:
        print("service %s has no image" % name); sys.exit(1)
    print(image)
' <<<"$cfg")" || fail "image list: $pairs"
    images="$(sort -u <<<"$pairs" | xargs)"
    [ "$(wc -l <<<"$pairs")" -eq 5 ] && [ -n "$images" ] \
        || fail "image list: expected one image for each of 5 services, got '$pairs'"
    for image in $images; do
        docker image inspect "$image" >/dev/null 2>&1 || missing="$missing $image"
    done
    [ -z "$missing" ] || fail "image(s) not pulled:$missing (run ./setup.sh --pull)"
    ok "all 5 service images are local: $images"
}

# --- live phase (stack up) --------------------------------------------------

in_php() { dc exec -T "$1" php -r "$2"; }

check_live() {
    check_images

    [ "$(docker network inspect -f '{{.Internal}}' "$NETWORK" 2>/dev/null)" = "true" ] \
        || fail "network $NETWORK is missing or not internal"
    ok "network $NETWORK is internal"

    # Every container of this project, including one-off cli runs.
    local seen="" id svc nets ports line
    for id in $(docker ps -q --filter "label=com.docker.compose.project=$PROJECT"); do
        svc="$(docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "$id")"
        nets="$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$id" | xargs)"
        ports="$(docker port "$id" || true)"
        seen="$seen $svc"
        if [ "$svc" = "front" ]; then
            [ -n "$ports" ] || fail "front publishes no port"
            while read -r line; do
                [ -z "$line" ] && continue
                [[ "$line" == "80/tcp -> 127.0.0.1:8080" ]] \
                    || fail "front publishes something other than 127.0.0.1:8080: '$line'"
            done <<<"$ports"
            ok "front publishes 127.0.0.1:8080 only"
        else
            [ "$nets" = "$NETWORK" ] || fail "$svc is on '$nets', must be on $NETWORK only"
            [ -z "$ports" ] || fail "$svc publishes a port: $ports"
            ok "$svc is on $NETWORK only and publishes no port"
        fi
    done
    for svc in db wordpress fake-toolkit front; do
        grep -qw -- "$svc" <<<"$seen" || fail "service $svc is not running (./setup.sh first)"
    done
    ok "seen running: db wordpress fake-toolkit front"

    # No route out, from wordpress (where plugins run) and fake-toolkit. Both
    # images have PHP; db has none and is covered by the checks above.
    for svc in wordpress fake-toolkit; do
        in_php "$svc" '$ip = gethostbyname("'"$OUTSIDE_NAME"'"); if ($ip !== "'"$OUTSIDE_NAME"'") { echo "resolved to $ip\n"; exit(1); }' \
            || fail "DNS for $OUTSIDE_NAME resolves inside $svc"
        ok "DNS for $OUTSIDE_NAME fails inside $svc"

        # A DNS query sent straight to an outside resolver, past Docker's.
        in_php "$svc" '$q = pack("nnnnnn", 0x1234, 0x0100, 1, 0, 0, 0) . "\x07example\x03com\x00" . pack("nn", 1, 1); $s = @fsockopen("udp://'"$OUTSIDE_IP"'", 53, $no, $msg, '"$TIMEOUT"'); if ($s) { stream_set_timeout($s, '"$TIMEOUT"'); @fwrite($s, $q); $r = @fread($s, 512); if ($r !== "" && $r !== false) { echo "answered\n"; exit(1); } }' \
            || fail "a raw UDP DNS query to $OUTSIDE_IP:53 is answered inside $svc"
        ok "a raw UDP DNS query to $OUTSIDE_IP:53 gets no answer inside $svc"

        in_php "$svc" '$s = @fsockopen("'"$OUTSIDE_NAME"'", 443, $no, $msg, '"$TIMEOUT"'); if ($s) { echo "connected\n"; exit(1); }' \
            || fail "TCP connect to $OUTSIDE_NAME:443 succeeds inside $svc"
        ok "TCP connect to $OUTSIDE_NAME:443 fails inside $svc"

        in_php "$svc" '$s = @fsockopen("'"$OUTSIDE_IP"'", 443, $no, $msg, '"$TIMEOUT"'); if ($s) { echo "connected\n"; exit(1); }' \
            || fail "TCP connect to $OUTSIDE_IP:443 succeeds inside $svc"
        ok "TCP connect to $OUTSIDE_IP:443 (raw IP) fails inside $svc"
    done

    # Raw curl, the way the eTranslation plugin went out. Required, never skipped.
    in_php wordpress 'exit(function_exists("curl_init") ? 0 : 1);' \
        || fail "PHP curl is missing in wordpress, so the raw-curl probe can't run"
    in_php wordpress '$c = curl_init("https://'"$OUTSIDE_IP"'/"); curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => '"$TIMEOUT"', CURLOPT_TIMEOUT => '"$TIMEOUT"', CURLOPT_SSL_VERIFYPEER => false)); $r = curl_exec($c); if ($r !== false) { echo "answered\n"; exit(1); }' \
        || fail "raw PHP curl to https://$OUTSIDE_IP/ gets an answer inside wordpress"
    ok "raw PHP curl to https://$OUTSIDE_IP/ fails inside wordpress"

    in_php wordpress '$ctx = stream_context_create(array("http" => array("timeout" => 5))); $b = @file_get_contents("http://fake-toolkit:8000/health", false, $ctx); if ($b === false) { exit(1); }' \
        || fail "the fake toolkit does not answer at http://fake-toolkit:8000/health from inside wordpress"
    ok "the fake toolkit answers from inside wordpress"

    check_host_listeners
    check_wp_layer
}

# The host's listening TCP ports (picked now, not hard-coded), tried from
# wordpress through the sandbox network's gateway address. Reaching the host is
# not reaching outside this machine, but a host service could relay. WARN only:
# closing it means a host firewall change, which is the user's call.
check_host_listeners() {
    local gw ports reachable
    gw="$(docker network inspect -f '{{range .IPAM.Config}}{{.Gateway}}{{end}}' "$NETWORK")"
    if [ -z "$gw" ]; then
        warn "the sandbox network has no gateway address; host listeners not probed"
        return 0
    fi
    if ! command -v ss >/dev/null 2>&1; then
        warn "ss not found; host listeners not probed"
        return 0
    fi
    # Listeners on all IPv4 addresses or on the gateway address itself.
    ports="$(ss -ltnH 2>/dev/null | awk '{print $4}' \
        | grep -E "^(0\.0\.0\.0|\*|${gw//./\\.}):[0-9]+$" | sed -E 's/.*://' | sort -un | head -20 | xargs || true)"
    if [ -z "$ports" ]; then
        ok "host listeners: none on all addresses or on the gateway $gw"
        return 0
    fi
    reachable="$(in_php wordpress '$open = array(); foreach (explode(" ", "'"$ports"'") as $p) { $s = @fsockopen("'"$gw"'", (int) $p, $no, $msg, 2); if ($s) { $open[] = $p; fclose($s); } } echo implode(" ", $open);')"
    if [ -n "$reachable" ]; then
        warn "the host answers from inside the sandbox on gateway $gw, TCP port(s): $reachable (of listening: $ports). Not a route outside this machine, but a host service on those ports could relay; closing it needs a host firewall change."
    else
        ok "host listeners ($ports) are not reachable from inside the sandbox via $gw"
    fi
}

# WordPress's own block (the second layer). Required once WordPress is
# installed; skippable only with --allow-uninstalled while it isn't, and even
# then the database must answer (so a DB error never looks like "not installed").
check_wp_layer() {
    local out
    if dc run --rm -T cli wp core is-installed >/dev/null 2>&1; then
        out="$(dc run --rm -T cli wp eval '$r = wp_remote_get( "https://wordpress.org/", array( "timeout" => 5 ) ); echo is_wp_error( $r ) ? $r->get_error_code() : "answered";' 2>/dev/null)" \
            || fail "could not run the WordPress HTTP API probe"
        [ "$out" = "http_request_not_executed" ] || fail "WordPress's HTTP API did not block an outside URL: $out"
        ok "WordPress blocks an outside URL itself (http_request_not_executed)"
        return 0
    fi
    [ "$ALLOW_UNINSTALLED" -eq 1 ] \
        || fail "WordPress is not installed or its database does not answer, so the WordPress HTTP API probe can't run (./setup.sh installs it)"
    dc run --rm -T cli wp db query 'SELECT 1' >/dev/null 2>&1 \
        || fail "the database does not answer, so the WordPress HTTP API probe can't run"
    echo "skip WordPress HTTP API probe (WordPress not installed yet; --allow-uninstalled)"
}

case "$PHASE" in
    config) check_config; check_images ;;
    live)   check_live ;;
    all)    check_config; check_live ;;
esac
echo "SANDBOX CHECK PASSED ($PHASE)"
