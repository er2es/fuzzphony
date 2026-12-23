#!/bin/sh
# CI: four throwaway PostgreSQL servers on ports 5441-5444 (ParaTest worker N uses port 5440+N, see CONTRIBUTING.md).
# Usage: tools/ci-pg-servers.sh <postgres major version>
set -eu
v="${1:?postgres major version}"
for i in 1 2 3 4; do
  docker run -d --name "fz-pt-$i" --tmpfs /var/lib/postgresql \
    -e POSTGRES_DB=fuzzphony_test -e POSTGRES_USER=fuzzphony -e POSTGRES_PASSWORD=fuzzphony \
    -p "544$i:5432" "postgres:$v" \
    -c fsync=off -c synchronous_commit=off -c full_page_writes=off -c shared_buffers=64MB -c max_connections=200
done
for i in 1 2 3 4; do
  n=0
  until docker exec "fz-pt-$i" pg_isready -U fuzzphony -d fuzzphony_test >/dev/null 2>&1; do
    n=$((n + 1)); [ "$n" -gt 60 ] && { echo "server $i did not start" >&2; exit 1; }
    sleep 1
  done
done
