#!/bin/sh
# Recommended start of the demo:  demo/up.sh [docker compose up arguments]   (instead of `docker compose up -d --build`)
#
# It starts a throwaway stand-in web server FIRST, so the progress page is on the published address while the images build:
#   1. stand-in = the pinned nginx image of Dockerfile (no volumes, read-only, nothing but the page files copied in)
#   2. `docker compose build`, the page shows the build as a running step (failed: the exact command to rerun)
#   3. the stand-in is removed right before `docker compose up -d`; the real web container then serves the same page with the live
#      init status (a switch-over of a couple of seconds, the page keeps polling)
# The stand-in is named after this compose project only and is removed on any exit, failure or Ctrl-C. Plain
# `docker compose up -d --build` still works; it just has no page during the build.
set -u
export MSYS_NO_PATHCONV=1 # Git Bash on Windows must not rewrite the container paths below
cd "$(dirname "$0")" || exit 1
P=${COMPOSE_PROJECT_NAME:-$(docker compose config 2>/dev/null | sed -n 's/^name: //p')}
BIND=${DEMO_BIND:-127.0.0.1}; PORT=${DEMO_PORT:-8000}
case $BIND in 127.*|0.0.0.0|localhost) H=localhost ;; *) H=$BIND ;; esac
URL=http://$H:$PORT
SI=$P-standin
T=$(mktemp -d); START=$(date +%s)
cleanup() { docker rm -fv "$SI" >/dev/null 2>&1; rm -rf "$T"; }
trap cleanup EXIT
trap 'exit 130' INT TERM

echo "Follow the progress at $URL"
have=0
# docker cp cannot write into a read-only container: the files go in through exec (stdin -> the tmpfs web root, renamed into place)
put() { docker exec -i "$SI" sh -c 'cat > /usr/share/nginx/html/.t && mv -f /usr/share/nginx/html/.t "/usr/share/nginx/html/$0"' "$1" < "$2"; }
docker rm -fv "$SI" >/dev/null 2>&1
IMG=$(sed -n 's/^ARG NGINX_IMAGE=//p' Dockerfile)
if docker run -d --name "$SI" --label "fuzzphony.standin=$P" --read-only --cap-drop ALL --security-opt no-new-privileges:true \
    --tmpfs /tmp --tmpfs /usr/share/nginx/html:uid=101,gid=101,mode=0755 -e NGINX_ENTRYPOINT_QUIET_LOGS=1 \
    -p "$BIND:$PORT:8080" "$IMG" >/dev/null 2>&1; then
    have=1
    put index.html docker/nginx/starting.html && put starting.css docker/nginx/starting.css && put starting.js docker/nginx/starting.js || have=0
else
    echo "(no progress page during the build: could not start the stand-in on $BIND:$PORT)"
fi

status() { # <status> <build state> <start state> <hint> <log line>
    [ "$have" = 1 ] || return 0
    printf '{"status":"%s","phase":1,"total":2,"current":"","started_at":%s,"elapsed":%s,"watch":"%s","hint":"%s","steps":[{"id":"build","name":"Build the images","state":"%s","seconds":0,"expected":0},{"id":"start","name":"Start the stack","state":"%s","seconds":0,"expected":0}],"log":["%s"]}\n' \
        "$1" "$START" "$(($(date +%s) - START))" "$URL" "$4" "$2" "$3" "$5" > "$T/init-status.json"
    put init-status.json "$T/init-status.json" >/dev/null 2>&1
}

status running running pending "docker compose logs init" "building the images (docker compose build)"
if ! docker compose build; then
    status failed failed pending "docker compose build" "the image build failed, run: docker compose build"
    echo "The image build failed. Run: docker compose build" >&2
    [ "$have" = 1 ] && sleep 5
    exit 1
fi
status running done running "docker compose logs init" "starting the stack (docker compose up -d)"
sleep 2
docker rm -fv "$SI" >/dev/null 2>&1; have=0
docker compose up -d "$@" || exit 1
echo "The stack is starting. Progress page: $URL (it opens the demo when it is ready). Details: docker compose logs -f init"
