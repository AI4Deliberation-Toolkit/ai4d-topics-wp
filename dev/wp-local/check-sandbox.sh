#!/usr/bin/env bash
# Dev only: proves the local WordPress (dev/wp-local) has no route out.
# Must pass before every use of the stack; every helper script runs it first.
# Exits non-zero, with the reason, on the first failure.
#
# Checks:
#   1. structure: the sandbox network is internal; wordpress, cli, db and the
#      fake toolkit are on it and on nothing else; only the front publishes a
#      port, and only on 127.0.0.1; the sandboxed services set dns: [127.0.0.1];
#   2. from inside the wordpress and fake-toolkit containers (with PHP, which
#      both images always have): outside DNS fails, a raw UDP DNS query to an
#      outside resolver gets no answer, a TCP connect to an outside name and to
#      an outside raw IP fails, and (wordpress) raw PHP curl gets no answer;
#   3. the fake toolkit answers over HTTP from inside the wordpress container;
#   4. when WordPress is installed: its HTTP API refuses an outside URL.
set -euo pipefail

cd "$(dirname "$0")"
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"

PROJECT=ai4d-wp-sandbox
NETWORK="${PROJECT}_sandbox"
OUTSIDE_NAME=example.com
OUTSIDE_IP=1.1.1.1

fail() { echo "SANDBOX CHECK FAILED: $*" >&2; exit 1; }
ok()   { echo "ok   $*"; }

dc() { docker compose "$@"; }

# --- 1. structure ---------------------------------------------------------

[ "$(docker network inspect -f '{{.Internal}}' "$NETWORK" 2>/dev/null)" = "true" ] \
    || fail "network $NETWORK is missing or not internal"
ok "network $NETWORK is internal"

# The configuration, for every service including the cli (which only runs on
# demand): only front may be on another network or publish a port.
dc --profile cli config --format json | python3 -c '
import json, sys
cfg = json.load(sys.stdin)
bad = []
for name, svc in cfg["services"].items():
    nets = sorted((svc.get("networks") or {}).keys())
    ports = svc.get("ports") or []
    if name == "front":
        if nets != ["front", "sandbox"]:
            bad.append("front is on %s" % nets)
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
    if svc.get("network_mode"):
        bad.append("%s sets network_mode" % name)
if not cfg["networks"]["sandbox"].get("internal"):
    bad.append("the sandbox network is not internal")
if bad:
    print("\n".join(bad)); sys.exit(1)
' || fail "the compose configuration breaks the sandbox (see above)"
ok "configuration: only front leaves the internal network; it publishes 127.0.0.1:8080 only"

running="$(dc ps --services --status running)"
for svc in db wordpress fake-toolkit front; do
    grep -qx "$svc" <<<"$running" || fail "service $svc is not running (docker compose up -d first)"
done

# Every container of this project, including one-off cli runs.
for id in $(docker ps -q --filter "label=com.docker.compose.project=$PROJECT"); do
    svc="$(docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "$id")"
    nets="$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$id" | xargs)"
    ports="$(docker port "$id" || true)"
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

# --- 2. no route out from inside the containers ---------------------------
# wordpress (where plugins run) and fake-toolkit; both images have PHP. db has
# no PHP; it is covered by the structural checks above.

in_php() { dc exec -T "$1" php -r "$2"; }

for svc in wordpress fake-toolkit; do
    in_php "$svc" '$ip = gethostbyname("'"$OUTSIDE_NAME"'"); if ($ip !== "'"$OUTSIDE_NAME"'") { echo "resolved to $ip\n"; exit(1); }' \
        || fail "DNS for $OUTSIDE_NAME resolves inside $svc"
    ok "DNS for $OUTSIDE_NAME fails inside $svc"

    # A DNS query sent straight to an outside resolver, past Docker's.
    in_php "$svc" '$q = pack("nnnnnn", 0x1234, 0x0100, 1, 0, 0, 0) . "\x07example\x03com\x00" . pack("nn", 1, 1); $s = @fsockopen("udp://'"$OUTSIDE_IP"'", 53, $no, $msg, 3); if ($s) { stream_set_timeout($s, 3); @fwrite($s, $q); $r = @fread($s, 512); if ($r !== "" && $r !== false) { echo "answered\n"; exit(1); } }' \
        || fail "a raw UDP DNS query to $OUTSIDE_IP:53 is answered inside $svc"
    ok "a raw UDP DNS query to $OUTSIDE_IP:53 gets no answer inside $svc"

    in_php "$svc" '$s = @fsockopen("'"$OUTSIDE_NAME"'", 443, $no, $msg, 5); if ($s) { echo "connected\n"; exit(1); }' \
        || fail "TCP connect to $OUTSIDE_NAME:443 succeeds inside $svc"
    ok "TCP connect to $OUTSIDE_NAME:443 fails inside $svc"

    in_php "$svc" '$s = @fsockopen("'"$OUTSIDE_IP"'", 443, $no, $msg, 5); if ($s) { echo "connected\n"; exit(1); } echo "  ($msg)\n";' \
        || fail "TCP connect to $OUTSIDE_IP:443 succeeds inside $svc"
    ok "TCP connect to $OUTSIDE_IP:443 (raw IP) fails inside $svc"
done

if in_php wordpress 'exit(function_exists("curl_init") ? 0 : 1);'; then
    in_php wordpress '$c = curl_init("https://'"$OUTSIDE_IP"'/"); curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => false)); $r = curl_exec($c); if ($r !== false) { echo "answered\n"; exit(1); }' \
        || fail "raw PHP curl to https://$OUTSIDE_IP/ gets an answer inside wordpress"
    ok "raw PHP curl to https://$OUTSIDE_IP/ fails inside wordpress"
fi

# --- 3. the fake toolkit answers ------------------------------------------

in_php wordpress '$ctx = stream_context_create(array("http" => array("timeout" => 5))); $b = @file_get_contents("http://fake-toolkit:8000/health", false, $ctx); if ($b === false) { exit(1); } echo "  $b\n";' \
    || fail "the fake toolkit does not answer at http://fake-toolkit:8000/health from inside wordpress"
ok "the fake toolkit answers from inside wordpress"

# --- 4. WordPress's own block (only once WordPress is installed) ----------

if dc run --rm -T cli wp core is-installed >/dev/null 2>&1; then
    out="$(dc run --rm -T cli wp eval '$r = wp_remote_get( "https://wordpress.org/", array( "timeout" => 5 ) ); echo is_wp_error( $r ) ? $r->get_error_code() : "answered";' 2>/dev/null)" \
        || fail "could not run the WordPress HTTP API check"
    [ "$out" = "http_request_not_executed" ] || fail "WordPress's HTTP API did not block an outside URL: $out"
    ok "WordPress blocks an outside URL itself (http_request_not_executed)"
else
    echo "skip WordPress HTTP API check (WordPress not installed yet)"
fi

echo "SANDBOX CHECK PASSED"
