#!/bin/sh
# Recommended start of the demo:  demo/up.sh [docker compose up arguments]   (instead of `docker compose up -d --build`)
#
# It starts a throwaway stand-in web server FIRST, so the progress page is on the published address while the images build:
#   1. stand-in = the pinned nginx image of Dockerfile (no volumes, read-only, the page files and the same strict headers copied in)
#   2. `docker compose build` and `docker compose pull` (the first-run image downloads): the page shows them as a running step
#      (failed: the exact command to rerun)
#   3. the stand-in is removed right before `docker compose up -d`; the real web container then serves the same page with the live
#      init status (a switch-over of a couple of seconds, the page keeps polling)
# The stand-in is named after this compose project only, carries a label with it, and is removed on any exit, failure or Ctrl-C.
# Use COMPOSE_FILE / COMPOSE_PROJECT_NAME for other files or project names. Plain `docker compose up -d --build` still works; it
# just has no page during the build.
set -u
export MSYS_NO_PATHCONV=1 # Git Bash on Windows must not rewrite the container paths below
cd "$(dirname "$0")" || exit 1
P=${COMPOSE_PROJECT_NAME:-$(docker compose config 2>/dev/null | sed -n 's/^name: //p')}
BIND=${DEMO_BIND:-127.0.0.1}; PORT=${DEMO_PORT:-8000}
case $BIND in 127.*|0.0.0.0|localhost) H=localhost ;; *) H=$BIND ;; esac
URL=http://$H:$PORT
SI=$P-standin
T=$(mktemp -d); START=$(date +%s)
# only a container that carries this project's label is ever removed
rm_si() { [ "$(docker inspect -f '{{index .Config.Labels "fuzzphony.standin"}}' "$SI" 2>/dev/null)" = "$P" ] && docker rm -fv "$SI" >/dev/null 2>&1; }
cleanup() { rm_si; rm -rf "$T"; }
trap cleanup EXIT
trap 'exit 130' INT TERM

echo "Follow the progress at $URL"
have=0
# docker cp cannot write into a read-only container: the files go in through exec (stdin -> a tmpfs, renamed into place)
put() { docker exec -i "$SI" sh -c 'cat > "$0.t" && mv -f "$0.t" "$0"' "$1" < "$2"; }
rm_si
IMG=$(sed -n 's/^ARG NGINX_IMAGE=//p' Dockerfile)
if docker run -d --name "$SI" --label "fuzzphony.standin=$P" --read-only --cap-drop ALL --security-opt no-new-privileges:true \
    --tmpfs /tmp --tmpfs /usr/share/nginx/html:uid=101,gid=101,mode=0755 --tmpfs /etc/nginx/conf.d:uid=101,gid=101,mode=0755 \
    -e NGINX_ENTRYPOINT_QUIET_LOGS=1 -p "$BIND:$PORT:8080" "$IMG" >/dev/null 2>&1; then
    printf 'server {\n  listen 8080;\n  root /usr/share/nginx/html;\n  include /etc/nginx/conf.d/starting-headers.inc;\n  location = /init-status.json { include /etc/nginx/conf.d/starting-headers.inc; add_header Cache-Control "no-store" always; }\n}\n' > "$T/default.conf"
    W=/usr/share/nginx/html
    have=1
    put $W/index.html docker/nginx/starting.html && put $W/starting.css docker/nginx/starting.css && put $W/starting.js docker/nginx/starting.js \
        && put /etc/nginx/conf.d/starting-headers.inc docker/nginx/starting-headers.conf && put /etc/nginx/conf.d/default.conf "$T/default.conf" \
        && docker exec "$SI" nginx -s reload >/dev/null 2>&1 || have=0
    [ "$have" = 1 ] || { rm_si; echo "(no progress page during the build: the stand-in could not be set up)"; }
else
    echo "(no progress page during the build: could not start the stand-in on $BIND:$PORT)"
fi

status() { # <status> <build state> <start state> <hint> <log line>
    [ "$have" = 1 ] || return 0
    printf '{"status":"%s","phase":1,"total":2,"current":"","started_at":%s,"elapsed":%s,"watch":"%s","hint":"%s","steps":[{"id":"build","name":"Build and download the images","state":"%s","seconds":0},{"id":"start","name":"Start the stack","state":"%s","seconds":0}],"log":["%s"]}\n' \
        "$1" "$START" "$(($(date +%s) - START))" "$URL" "$4" "$2" "$3" "$5" > "$T/init-status.json"
    put /usr/share/nginx/html/init-status.json "$T/init-status.json" >/dev/null 2>&1
}

status running running pending "docker compose logs init" "building and downloading the images"
if ! docker compose build; then
    status failed failed pending "docker compose build" "the image build failed, run: docker compose build"
    echo "The image build failed. Run: docker compose build" >&2
    [ "$have" = 1 ] && sleep 5
    exit 1
fi
docker compose pull --ignore-buildable --quiet || echo "(image download failed or not supported, docker compose up -d will retry)"
status running done running "docker compose logs init" "starting the stack (docker compose up -d)"
sleep 2
rm_si; have=0
docker compose up -d "$@" || exit 1
echo "The stack is starting. Progress page: $URL (it opens the demo when it is ready). Details: docker compose logs -f init"
