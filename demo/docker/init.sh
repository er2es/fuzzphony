#!/bin/sh
# One-shot bootstrap, safe to run on every `docker compose up`:
#   refuse default secrets on a published address, create / update the application role, seed the catalogue only
#   if it is missing, apply the schema (idempotent), index only when there is something to index, grant the
#   application role what it needs, then run the doctor. Exit code != 0 keeps the rest of the stack from starting.
#
# init itself connects as the database owner (PGUSER / DATABASE_URL), which has no statement_timeout, so seeding and
# reindexing are never cut short; php-fpm and the worker connect as the application role configured below.
set -eu

cd /app/demo
: "${DEMO_ROWS:=500000}"
: "${DEMO_REINDEX:=auto}"   # auto | always | never
: "${DEMO_ERP:=1}"            # 1 seeds the ERP data set (about 520 000 rows), 0 creates its tables empty (a fast stack)
: "${DEMO_LINKAGE:=1}"        # 1 seeds the record-linkage data set (DEMO_LINKAGE_ROWS persons + companies), trains and dedupes it; 0 = no linkage at all (no tables, no pages)
: "${DEMO_LINKAGE_ROWS:=200000}" # the linkage data (about 150 000 persons + 50 000 companies); DEMO_ROWS is the search catalogue only
: "${DEMO_LINKAGE_WORKERS:=4}"   # parallel scoring processes of the dedupe (--workers=N); 1 = serial
: "${DEMO_LINKAGE_DEDUPE:=1}"      # 1 runs the batch dedupe of both linkage profiles after training (the Clusters / Review / Quality tabs), 0 skips it

# --- live progress for the "starting" page (web serves /status/status.json as /init-status.json; see docker/nginx) -------------------------
# Every log line and every phase change rewrites the file atomically (tmp + mv). Nothing secret goes in: lines are stripped of URLs,
# password/secret/token assignments and control characters and cut at 200 characters.
STATUS_DIR=${DEMO_STATUS_DIR:-/status}
ST=/tmp/initst
rm -rf "$ST"; mkdir -p "$ST"; : > "$ST/log"
START=$(date +%s)
{
    echo 'db|Safety checks and application role'
    echo 'seed|Seed the search catalogue and demo data'
    [ "$DEMO_LINKAGE" = 0 ] || echo 'lkgen|Generate the linkage data set'
    echo 'schema|Apply the schema'
    echo 'index|Index the data and build vocabularies'
    [ "$DEMO_LINKAGE" = 0 ] || echo 'train|Train the linkage models'
    [ "$DEMO_LINKAGE" = 0 ] || [ "$DEMO_LINKAGE_DEDUPE" = 0 ] || echo 'dedupe|Deduplicate the linkage data'
    echo 'grants|Grants and doctor'
} > "$ST/steps"
# where to watch: the published address (localhost for the loopback / all-interfaces binds), never guessed
case "${DEMO_BIND:-127.0.0.1}" in 127.*|0.0.0.0|localhost) WATCH_HOST=localhost ;; *) WATCH_HOST=$DEMO_BIND ;; esac
WATCH_URL="http://$WATCH_HOST:${DEMO_PORT:-8000}"
sanitise() { # lines on stdin -> JSON-safe, secret-free lines (self-check: docker/test-sanitise.sh)
    tr -d '\000-\037\177' | sed -E '
        s#://[^[:space:]]*@#://<hidden>@#g
        s/([A-Za-z_-]*([Pp][Aa][Ss][Ss]|[Pp][Ww][Dd]|[Ss][Ee][Cc][Rr][Ee][Tt]|[Tt][Oo][Kk][Ee][Nn]|[Kk][Ee][Yy]|[Aa][Uu][Tt][Hh][Oo][Rr][Ii][Zz][Aa][Tt][Ii][Oo][Nn])[A-Za-z_-]*["'"'"']?[[:space:]]*[=:][[:space:]]*)(Bearer[[:space:]]+)?["'"'"']?[^[:space:]"'"'"',;&]*/\1<hidden>/g' | cut -c1-200 | sed 's/\\/\\\\/g; s/"/\\"/g'
}
write_status() { # <running|done|failed>
    [ -d "$STATUS_DIR" ] && [ -w "$STATUS_DIR" ] || return 0
    t=$(date +%s); n=0; phase=0; cur=''; steps=''
    while IFS='|' read -r id name; do
        n=$((n + 1)); st=pending; sec=0
        [ -f "$ST/$id.state" ] && st=$(cat "$ST/$id.state")
        case $st in running) sec=$((t - $(cat "$ST/$id.t0"))); phase=$n; cur=$name ;; done|failed) sec=$(cat "$ST/$id.sec") ;; esac
        steps="$steps${steps:+,}{\"id\":\"$id\",\"name\":\"$name\",\"state\":\"$st\",\"seconds\":$sec}"
    done < "$ST/steps"
    lines=$(tail -n 15 "$ST/log" | sed 's/.*/"&"/' | paste -sd, -)
    printf '{"status":"%s","phase":%s,"total":%s,"current":"%s","started_at":%s,"now":%s,"elapsed":%s,"watch":"%s","steps":[%s],"log":[%s]}\n' \
        "$1" "$phase" "$n" "$cur" "$START" "$t" "$((t - START))" "$WATCH_URL" "$steps" "$lines" > "$STATUS_DIR/.status.tmp" \
        && chmod 644 "$STATUS_DIR/.status.tmp" && mv -f "$STATUS_DIR/.status.tmp" "$STATUS_DIR/status.json"
}
finish_step() { # <final state: done|failed>
    [ -f "$ST/cur" ] || return 0
    id=$(cat "$ST/cur"); echo "$1" > "$ST/$id.state"; echo $(( $(date +%s) - $(cat "$ST/$id.t0") )) > "$ST/$id.sec"; rm -f "$ST/cur"
}
step() { # <id>: the previous phase is done, this one runs
    finish_step done
    echo "$1" > "$ST/cur"; echo running > "$ST/$1.state"; date +%s > "$ST/$1.t0"
    write_status running || true
}
on_exit() {
    rc=$?
    if [ "$rc" -ne 0 ]; then
        finish_step failed
        printf '[init] failed (exit %s), see: docker compose logs init\n' "$rc"
        printf 'failed (exit %s)\n' "$rc" | sanitise >> "$ST/log"; write_status failed || true
    else
        finish_step done
        write_status done || true
    fi
}
trap on_exit EXIT
trap 'exit 143' TERM INT # a stopped init ends as failed, never as a stale "running"
log() { printf '[init] %s\n' "$*"; printf '%s\n' "$*" | sanitise >> "$ST/log"; write_status running || true; }
watch_hint() {
    printf '[init] +----------------------------------------------------------+\n[init] |  Follow the progress at %-33s|\n[init] +----------------------------------------------------------+\n' "$WATCH_URL"
    printf 'Follow the progress at %s\n' "$WATCH_URL" | sanitise >> "$ST/log"
}
watch_hint
step db
APP_ROLE=fuzzphony_app
APP_STATEMENT_TIMEOUT=5s

# The documented defaults are fine on 127.0.0.1, never on an address other machines can reach.
is_loopback() { case "$1" in 127.*|localhost|::1|'[::1]') return 0 ;; *) return 1 ;; esac; }
if ! is_loopback "${DEMO_BIND:-127.0.0.1}" && [ "${APP_SECRET:-}" = demo-only-not-a-secret-change-me ]; then
    log "refusing to start: the web port is published on ${DEMO_BIND}, but DEMO_APP_SECRET is still the documented default."
    log "set DEMO_APP_SECRET to a random value (e.g. openssl rand -hex 32), or keep DEMO_BIND=127.0.0.1"
    exit 1
fi
if ! is_loopback "${DEMO_DB_BIND:-127.0.0.1}" && [ "${PGPASSWORD:-}" = fuzzphony ]; then
    log "refusing to start: the database port is published on ${DEMO_DB_BIND}, but DEMO_DB_PASSWORD is still the documented default."
    log "set DEMO_DB_PASSWORD to a random value (letters, digits, - and _), or keep DEMO_DB_BIND=127.0.0.1"
    exit 1
fi

until pg_isready -q; do log "waiting for the database"; sleep 2; done

# The role php-fpm and the worker use: no superuser, no DDL, and every statement is cut off after
# $APP_STATEMENT_TIMEOUT, so no request can keep the database busy. Re-applied on every start.
log "configuring the application role $APP_ROLE (statement_timeout $APP_STATEMENT_TIMEOUT)"
psql -q -v ON_ERROR_STOP=1 -v role="$APP_ROLE" -v password="$PGPASSWORD" -v timeout="$APP_STATEMENT_TIMEOUT" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN', :'role') WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = :'role') \gexec
ALTER ROLE :"role" WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'password';
ALTER ROLE :"role" SET statement_timeout = :'timeout';
ALTER ROLE :"role" SET log_parameter_max_length = 0;
ALTER ROLE :"role" SET log_parameter_max_length_on_error = 0;
SQL

step seed
seeded=0
if [ "$(psql -tAc "SELECT to_regclass('bench_product') IS NOT NULL")" = t ]; then
    log "catalogue present, not seeding (docker compose down -v to start over)"
else
    log "seeding $DEMO_ROWS products (benchmarks/seed.sql)"
    # -1: one transaction, so an interrupted seed leaves nothing behind and the next start seeds again.
    # (no slow-statement logging or notices: the bulk INSERT would otherwise be dumped into the log)
    PGOPTIONS='-c log_min_duration_statement=-1 -c client_min_messages=warning' \
        psql -q -1 -v rows="$DEMO_ROWS" -f /app/benchmarks/seed.sql
    seeded=1
fi

# The small multilingual catalogue of the /languages page, seeded the same way (only while it is missing).
lang_seeded=0
if [ "$(psql -tAc "SELECT to_regclass('lang_product') IS NOT NULL")" = t ]; then
    log "multilingual catalogue present, not seeding"
else
    log "seeding the multilingual catalogue (sql/lang_product.sql)"
    psql -q -1 -v ON_ERROR_STOP=1 -f sql/lang_product.sql
    lang_seeded=1
fi

# The demo's synonyms (the /synonyms page edits them), seeded the same way.
if [ "$(psql -tAc "SELECT to_regclass('demo_synonym_entry') IS NOT NULL")" = t ]; then
    log "synonyms present, not seeding"
else
    log "seeding the synonyms (sql/demo_synonym.sql)"
    psql -q -1 -v ON_ERROR_STOP=1 -f sql/demo_synonym.sql
fi

# Japanese, Chinese and Korean products and their synonym lists (the /languages page, lang_ja/lang_zh/lang_ko): their own seed, so a
# demo volume from before 1.2 gets them too (decided by the rows, not by the tables).
cjk_seeded=0
if [ "$(psql -tAc "SELECT EXISTS (SELECT 1 FROM lang_product WHERE lang = 'ja')")" = t ]; then
    log "Japanese, Chinese and Korean catalogue present, not seeding"
else
    log "seeding the Japanese, Chinese and Korean catalogue (sql/lang_cjk.sql)"
    psql -q -1 -v ON_ERROR_STOP=1 -f sql/lang_cjk.sql
    cjk_seeded=1
fi

# The intranet notes of the /under-the-hood/security page, seeded the same way (only while the table is missing).
note_seeded=0
# A volume seeded by an earlier version of this script has the table in the schema `fuzzphony` (the owner role is called
# fuzzphony, so an unqualified CREATE TABLE lands in that schema once it exists), where the application role cannot see it:
# drop that copy with its sync trigger function (the seed is re-created in `public` below, and the index is rebuilt).
if [ "$(psql -tAc "SELECT to_regclass('public.demo_note') IS NULL AND to_regclass('fuzzphony.demo_note') IS NOT NULL")" = t ]; then
    log "moving the intranet notes out of the fuzzphony schema (re-seeding them in public)"
    psql -q -v ON_ERROR_STOP=1 <<'SQL'
DROP TABLE fuzzphony.demo_note;
DROP FUNCTION IF EXISTS fuzzphony.fuzzphony_sync_intranet__demo_note();
SQL
fi
if [ "$(psql -tAc "SELECT to_regclass('public.demo_note') IS NOT NULL")" = t ]; then
    log "intranet notes present, not seeding"
else
    log "seeding the intranet notes (sql/demo_note.sql)"
    psql -q -1 -v ON_ERROR_STOP=1 -f sql/demo_note.sql
    note_seeded=1
fi

# The ERP-like data set (customers, contacts, addresses, orders, lines) behind the indexes people, companies, orders and site,
# seeded the same way. DEMO_ERP=0 creates the tables without rows, so the indexes stay valid.
erp_seeded=0
if [ "$(psql -tAc "SELECT to_regclass('public.erp_customer') IS NOT NULL")" = t ]; then
    log "ERP data set present, not seeding"
else
    customers=100000
    [ "$DEMO_ERP" = 0 ] && customers=0
    log "seeding the ERP data set ($customers customers, sql/erp.sql)"
    PGOPTIONS='-c client_min_messages=warning' psql -q -1 -v ON_ERROR_STOP=1 -v customers="$customers" -f sql/erp.sql
    erp_seeded=1
fi

# `erp_address.line` (zip, city and street as one text) is the one value of the `address` field of the index people. A volume
# seeded before it existed gets the column here (a generated one: it follows the columns, nothing to keep in sync), and people is
# indexed again below because its definition changed.
if [ "$(psql -tAc "SELECT to_regclass('public.erp_address') IS NOT NULL AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'erp_address' AND column_name = 'line')")" = t ]; then
    log "adding erp_address.line (the one address text of the index people)"
    psql -q -v ON_ERROR_STOP=1 -c "ALTER TABLE erp_address ADD COLUMN line text GENERATED ALWAYS AS (zip || ' ' || city || ', ' || street) STORED"
    erp_seeded=1
fi

# The record-linkage data set of the /linkage pages (tools/linkage/generate.sql: persons and companies, 3:1, hu + en, with known duplicates
# and the truth column entity_id), fixed seed. DEMO_LINKAGE=0 creates nothing of it: no tables, no indexes, no profiles (the Kernel loads
# config/linkage/ only when it is on).
lk_seeded=0
lkt_seeded=0
if [ "$DEMO_LINKAGE" != 0 ]; then
    step lkgen
    # search_path=public: on a volume that already has the schema `fuzzphony` (the owner role is called so) an unqualified CREATE TABLE would land there, out of the sources' sight (42P01 on the lk_people reindex)
    if [ "$(psql -tAc "SELECT to_regclass('public.lk_person') IS NOT NULL")" = t ]; then
        log "linkage data set present, not seeding"
    else
        log "seeding the linkage data set ($DEMO_LINKAGE_ROWS rows, tools/linkage/generate.sql)"
        (cd /app && PGOPTIONS='-c client_min_messages=warning -c search_path=public' psql -q -v ON_ERROR_STOP=1 -v rows="$DEMO_LINKAGE_ROWS" -v seed=42 -f tools/linkage/generate.sql >/dev/null)
        lk_seeded=1
    fi
    # The tenant sample of the Linkage dropdown (/linkage/security): a fifth of the people split into two companies (sql/lk_tenant.sql), in
    # the same search_path=public way as the data set above.
    if [ "$(psql -tAc "SELECT to_regclass('public.lk_tenant_person') IS NOT NULL")" = t ]; then
        log "linkage tenant sample present, not seeding"
    else
        log "seeding the linkage tenant sample (sql/lk_tenant.sql)"
        PGOPTIONS='-c client_min_messages=warning -c search_path=public' psql -q -v ON_ERROR_STOP=1 -f sql/lk_tenant.sql
        lkt_seeded=1
    fi
    # The place gazetteer (the Places page, fuzzphony.linkage.gazetteer_paths): the shipped samples, copied where a locale has no file yet (-n keeps an edited one),
    # before the training, so the first weights are trained with it and the doctor has nothing to say.
    places_dir="${DEMO_PLACES_DIR:-/places}"
    mkdir -p "$places_dir" && for l in hu en; do
        [ -f "/app/src/RecordLinkage/Resources/places/$l.sample.csv" ] && cp -n "/app/src/RecordLinkage/Resources/places/$l.sample.csv" "$places_dir/$l.places.csv"
    done
    # what the Processing page shows besides the run ledger: the time of each step and the workers used (the library records neither)
    psql -q -v ON_ERROR_STOP=1 -c "CREATE TABLE IF NOT EXISTS public.demo_lk_processing (step text NOT NULL, profile text NOT NULL, seconds numeric NOT NULL, workers int NOT NULL DEFAULT 1, rows_in bigint NOT NULL DEFAULT 0, recorded_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (step, profile))"
else
    log "record linkage is off (DEMO_LINKAGE=0): no linkage tables, indexes or pages"
fi

step schema
watch_hint
log "applying the schema"
php bin/console fuzzphony:schema --apply --no-interaction

# Rows the demo adds on top of its seeds (a few televisions, twelve projectors for Tune), idempotent, after the schema so the sync triggers see them.
psql -q -v ON_ERROR_STOP=1 -f sql/demo_additions.sql

# Right after the schema was created an index table is empty; an existing one is kept in sync by the
# triggers + the worker, so a full reindex on every start would only cost time. Decided per index.
needs_reindex() { # <index> <its source was just seeded: 0|1>
    case "$DEMO_REINDEX" in always) return 0 ;; never) return 1 ;; esac
    [ "$2" = 1 ] || [ "$(psql -tAc "SELECT EXISTS (SELECT 1 FROM fuzzphony.fuzzphony_$1)")" != t ]
}
step index
indexes='catalog lang_en lang_de lang_fr lang_es lang_hu lang_ja lang_zh lang_ko intranet people people_whole companies orders site'
[ "$DEMO_LINKAGE" != 0 ] && indexes="$indexes lk_people lk_companies lk_tenant_people"
for index in $indexes; do
    case "$index" in catalog) fresh=$seeded ;; lk_people|lk_companies) fresh=$lk_seeded ;; lk_tenant_people) fresh=$lkt_seeded ;; intranet) fresh=$note_seeded ;; lang_ja|lang_zh|lang_ko) fresh=$cjk_seeded ;; people|people_whole|companies|orders|site) fresh=$erp_seeded ;; *) fresh=$lang_seeded ;; esac
    if needs_reindex "$index" "$fresh"; then
        log "reindexing $index"
        php bin/console fuzzphony:reindex "$index" --batch=20000 --no-interaction
    else
        log "index $index present, not reindexing (DEMO_REINDEX=always forces it)"
    fi
done

# A full reindex fills the vocabulary ("did you mean"); an index that already existed (an upgraded demo volume) has an
# empty one, because the table is new: fill just that.
for index in $indexes; do
    if [ "$(psql -tAc "SELECT NOT EXISTS (SELECT 1 FROM fuzzphony.fuzzphony_${index}__vocab)")" = t ]; then
        log "building the vocabulary of $index"
        php bin/console fuzzphony:reindex "$index" --vocabulary --no-interaction
    fi
done

# The trained weights of the two link profiles (Fellegi-Sunter, learned from the index itself, no labels). `--if-stale` trains only when
# there are no weights yet, the profile changed or the row count is 25 % off, so a restart costs nothing; the worker keeps them fresh.
# With DEMO_LINKAGE=0 none of this runs and the demo has no linkage at all.
if [ "$DEMO_LINKAGE" != 0 ]; then
    now() { psql -tAc "SELECT extract(epoch FROM clock_timestamp())"; }
    rec() { # <step> <profile> <start epoch> <workers> <rows>: one row per step for the Processing page
        psql -q -v ON_ERROR_STOP=1 -c "INSERT INTO public.demo_lk_processing (step, profile, seconds, workers, rows_in) VALUES ('$1', '$2', extract(epoch FROM clock_timestamp()) - $3, $4, $5) ON CONFLICT (step, profile) DO UPDATE SET seconds = EXCLUDED.seconds, workers = EXCLUDED.workers, rows_in = EXCLUDED.rows_in, recorded_at = now()"
    }
    step train
    watch_hint
    weights="$(psql -tAc "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE '%linkage_weights' ORDER BY schemaname LIMIT 1")"
    workers_opt=""
    [ "$DEMO_LINKAGE_WORKERS" -gt 1 ] && workers_opt="--workers=$DEMO_LINKAGE_WORKERS"
    for profile in person company; do
        log "training the linkage profile $profile"
        t0="$(now)"
        php bin/console fuzzphony:linkage:train "$profile" --if-stale --no-interaction
        # recorded only when this start trained (a restart that found fresh weights leaves the first measurement)
        if [ "$(psql -tAc "SELECT EXISTS (SELECT 1 FROM $weights WHERE profile = '$profile' AND tenant = '' AND active AND trained_at >= to_timestamp($t0))")" = t ]; then
            rec train "$profile" "$t0" 1 "$(psql -tAc "SELECT count(*) FROM public.lk_${profile}")"
        fi
    done
    log "training the linkage profile tenant_person (one model per company)"
    php bin/console fuzzphony:linkage:train tenant_person --all-tenants --if-stale --min-rows=300 --no-interaction || log "the training of tenant_person failed, skipped (the /linkage/security page says so)"
    # The batch dedupe (clusters, review queue) of the whole register, once per start unless a run is already stored (a restart costs nothing).
    if [ "$DEMO_LINKAGE_DEDUPE" != 0 ]; then
        step dedupe
        for profile in person company; do
            # a finished run is kept: a restart costs nothing; an interrupted one is resumed, else restarted; the stack never waits on a failed dedupe
            runs="$(psql -tAc "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE '%lk\_${profile}\_\_runs' ORDER BY schemaname LIMIT 1")"
            if [ -n "$runs" ] && [ "$(psql -tAc "SELECT EXISTS (SELECT 1 FROM $runs WHERE tenant = '' AND kind = 'batch' AND status = 'done')")" = t ]; then
                # an incremental profile (person) also needs its ledger, which only a batch run fills: a stack from before the ledger deduplicates once more
                ledger="$(psql -tAc "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE '%lk\_${profile}\_\_rows' ORDER BY schemaname LIMIT 1")"
                if [ -z "$ledger" ] || [ "$(psql -tAc "SELECT EXISTS (SELECT 1 FROM $ledger)")" = t ]; then
                    log "the linkage profile $profile is already deduplicated"
                    continue
                fi
                log "the linkage profile $profile has no incremental ledger yet: deduplicating once more"
            fi
            log "deduplicating the linkage profile $profile"
            t0="$(now)"
            if php bin/console fuzzphony:linkage:dedupe "$profile" --resume --no-interaction $workers_opt || php bin/console fuzzphony:linkage:dedupe "$profile" --restart --no-interaction $workers_opt; then
                rec dedupe "$profile" "$t0" "$DEMO_LINKAGE_WORKERS" "$(psql -tAc "SELECT count(*) FROM public.lk_${profile}")"
            else
                log "the dedupe of $profile failed, skipped"
            fi
        done
        # the tenant sample: one run per company
        runs="$(psql -tAc "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE '%lk\_tenant\_person\_\_runs' ORDER BY schemaname LIMIT 1")"
        if [ -n "$runs" ] && [ "$(psql -tAc "SELECT count(DISTINCT tenant) FROM $runs WHERE tenant <> '' AND kind = 'batch' AND status = 'done'")" = 2 ]; then
            log "the linkage profile tenant_person is already deduplicated"
        else
            log "deduplicating the linkage profile tenant_person"
            php bin/console fuzzphony:linkage:dedupe tenant_person --resume --no-interaction || php bin/console fuzzphony:linkage:dedupe tenant_person --restart --no-interaction || log "the dedupe of tenant_person failed, skipped"
        fi
    fi
fi

# Read access to the catalogue (and to edit the synonym lists), and to Fuzzphony's own schema what the search, the sync triggers and the worker need
# (the index tables, the sync queue and watch log, the version table); no DDL anywhere. This is the search + worker role of docs/roles.md
# (init itself is the owner/admin); `bin/console fuzzphony:schema <index> --dump-grants --role=search|worker` prints the narrow grants a stricter install would use.
step grants
watch_hint
log "granting $APP_ROLE access"
psql -q -v ON_ERROR_STOP=1 -v role="$APP_ROLE" <<'SQL'
GRANT USAGE ON SCHEMA public TO :"role";
GRANT SELECT ON ALL TABLES IN SCHEMA public TO :"role";
-- the tables the app writes outside Fuzzphony's schema: the synonym lists the /synonyms page edits
GRANT INSERT, UPDATE, DELETE ON demo_synonym_entry, demo_synonym_version TO :"role";
-- and the one write of the ERP page's sync demonstration (/erp?tab=sync): it moves an address to another city, nothing else (not even
-- another column of that table: the other ERP tables stay read-only for the application)
GRANT UPDATE (city) ON erp_address TO :"role";
GRANT USAGE ON SCHEMA fuzzphony TO :"role";
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA fuzzphony TO :"role";
-- (the dedupe decisions of the /linkage review tab, DEMO_ALLOW_DECIDE=1, take the audit sequence)
GRANT USAGE, UPDATE ON ALL SEQUENCES IN SCHEMA fuzzphony TO :"role";
SQL

# The Live changes page (/linkage/live, DEMO_ALLOW_LIVE, same rule as the other switches) writes person rows of the linkage data and nothing else:
# insert, edit of the six compared columns, delete. Granted only when the switch resolves to on, so a public stack has no write path at all.
case "$(printf %s "${DEMO_ALLOW_LIVE:-}" | tr 'A-Z' 'a-z')" in
    1|true|yes|on) live_on=1 ;; 0|false|no|off) live_on=0 ;;
    *) if is_loopback "${DEMO_BIND:-127.0.0.1}"; then live_on=1; else live_on=0; fi ;;
esac
if [ "$DEMO_LINKAGE" != 0 ] && [ "$live_on" = 1 ]; then
    log "granting $APP_ROLE the writes of the Live changes page (lk_person)"
    psql -q -v ON_ERROR_STOP=1 -v role="$APP_ROLE" <<'SQL'
GRANT INSERT (locale, name, mother_name, birth_place, birth_date, tax_id, entity_id, flags) ON lk_person TO :"role";
GRANT UPDATE (name, mother_name, birth_place, birth_date, tax_id) ON lk_person TO :"role";
GRANT DELETE ON lk_person TO :"role";
SQL
elif [ "$DEMO_LINKAGE" != 0 ]; then
    # a stack that had the switch on and now has it off (or a public bind) must not keep the writes of an earlier start
    psql -q -v ON_ERROR_STOP=1 -v role="$APP_ROLE" <<'SQL'
REVOKE INSERT, UPDATE, DELETE ON lk_person FROM :"role";
SQL
fi

php bin/console fuzzphony:doctor --no-interaction
log "done"
watch_hint
