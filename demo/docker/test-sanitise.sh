#!/bin/sh
# Self-check of init.sh's sanitise() (secrets masked, JSON-safe): sh demo/docker/test-sanitise.sh
here=$(cd "$(dirname "$0")" && pwd)
eval "$(sed -n '/^sanitise()/,/^}/p' "$here/init.sh")"
fail=0
check() { # <input> <must not contain> [<must contain>]
    out=$(printf '%s\n' "$1" | sanitise)
    case $out in *"$2"*) echo "FAIL leaks '$2': $out"; fail=1 ;; esac
    [ -z "${3:-}" ] || case $out in *"$3"*) ;; *) echo "FAIL lost '$3': $out"; fail=1 ;; esac
}
check 'password=hunter2 next' hunter2 next
check 'password: hunter2' hunter2
check '{"password":"hunter2","x":1}' hunter2 'x'
check 'PGPASSWORD=hunter2' hunter2
check 'pass=hunter2' hunter2
check 'api_key=abc123' abc123
check 'API-KEY: abc123' abc123
check 'secret=abc123' abc123
check 'APP_SECRET=abc123' abc123
check 'token: abc123' abc123
check 'Authorization: Bearer abc123' abc123
check "dsn postgresql://u:p@ss/w0rd@db:5432/x?x=1 end" 'w0rd' end
check 'postgresql://fuzzphony:hunter2@db:5432/fuzzphony' hunter2
check 'reindexing lang_fr' 'zzzz' 'reindexing lang_fr'
check 'Follow the progress at http://localhost:8000' 'zzzz' 'http://localhost:8000'
tab=$(printf 'a\tb')
check "$tab" "$(printf '\t')" 'a'
check 'say "hi" \ back' 'zzzz' '\"hi\"'
# status.json carries the writer's own clock ("now") so the page can age a quiet running step
d=$(mktemp -d); ST=$d/st; mkdir -p "$ST"; : > "$ST/log"; STATUS_DIR=$d; START=$(( $(date +%s) - 5 )); WATCH_URL=x
printf 'a|A
b|B
' > "$ST/steps"; echo running > "$ST/a.state"; date +%s > "$ST/a.t0"
eval "$(sed -n '/^write_status()/,/^}/p' "$here/init.sh")"
write_status running
case $(cat "$d/status.json") in *'"now":'[0-9]*',"elapsed":5,'*'"seconds":0'*) ;; *) echo "FAIL status.json: $(cat "$d/status.json")"; fail=1 ;; esac
rm -rf "$d"
[ "$fail" = 0 ] && echo "sanitise: all cases ok"
exit $fail
