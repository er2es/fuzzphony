-- Verification of the generator: determinism, row counts and ratios, variants per entity, observed corruption rates vs the header,
-- name frequency sanity. Runs the generator twice (same session, so the temp pool table is there).
--
--   psql -v rows=100000 -v seed=42 -f tools/linkage/verify.sql
--
-- The id checksums are checked on the PHP side: php tools/linkage/verify-ids.php
\set ON_ERROR_STOP on
\if :{?rows}
\else
  \set rows 100000
\endif
\if :{?seed}
\else
  \set seed 42
\endif
\pset footer off
\timing off

\echo == determinism: two runs, same seed
\ir generate.sql
SELECT (SELECT md5(string_agg(t::text, '|' ORDER BY id)) FROM lk_person t) AS p1, (SELECT md5(string_agg(t::text, '|' ORDER BY id)) FROM lk_company t) AS c1 \gset
\ir generate.sql
SELECT (SELECT md5(string_agg(t::text, '|' ORDER BY id)) FROM lk_person t) AS p2, (SELECT md5(string_agg(t::text, '|' ORDER BY id)) FROM lk_company t) AS c2 \gset
SELECT :'p1' AS person_md5, :'c1' AS company_md5, (:'p1' = :'p2' AND :'c1' = :'c2') AS deterministic;
SELECT CASE WHEN :'p1' = :'p2' AND :'c1' = :'c2' THEN 1 ELSE 0 END AS det \gset
\if :det
\else
  \echo DETERMINISM FAILED
  \quit
\endif

\echo == row counts and ratios
SELECT (SELECT count(*) FROM lk_person) AS persons, (SELECT count(*) FROM lk_company) AS companies,
       (SELECT count(*) FROM lk_person) + (SELECT count(*) FROM lk_company) AS total, :rows AS requested,
       round((SELECT count(*) FROM lk_person)::numeric / NULLIF((SELECT count(*) FROM lk_company), 0), 2) AS person_per_company;
SELECT 'person' AS tbl, count(*) FILTER (WHERE locale = 'hu') AS hu, count(*) FILTER (WHERE locale = 'en') AS en,
       round(count(*) FILTER (WHERE locale = 'hu')::numeric / NULLIF(count(*) FILTER (WHERE locale = 'en'), 0), 2) AS hu_per_en
FROM lk_person
UNION ALL
SELECT 'company', count(*) FILTER (WHERE locale = 'hu'), count(*) FILTER (WHERE locale = 'en'),
       round(count(*) FILTER (WHERE locale = 'hu')::numeric / NULLIF(count(*) FILTER (WHERE locale = 'en'), 0), 2)
FROM lk_company;

\echo == rows per entity (configured: 1 = 40 %, 2 = 45 %, 3 = 12 %, 4 = 3 % of entities; the last entity is cut by the row limit)
SELECT 'person' AS tbl, n AS variants, count(*) AS entities, round(100.0 * count(*) / sum(count(*)) OVER (), 1) AS pct
FROM (SELECT count(*) AS n FROM lk_person GROUP BY entity_id) s GROUP BY n
UNION ALL
SELECT 'company', n, count(*), round(100.0 * count(*) / sum(count(*)) OVER (), 1)
FROM (SELECT count(*) AS n FROM lk_company GROUP BY entity_id) s GROUP BY n
ORDER BY 1, 2;

\echo == corruption: observed vs configured (denominator = rows the corruption can apply to; est = estimated from known shares)
WITH p AS (
    SELECT count(*) AS n, count(*) FILTER (WHERE locale = 'hu') AS hu,
           count(*) FILTER (WHERE 'married_form' = ANY(flags)) AS mf, count(*) FILTER (WHERE 'missing_place' = ANY(flags)) AS mp,
           count(*) FILTER (WHERE 'missing_date' = ANY(flags)) AS md, count(*) FILTER (WHERE 'id_missing' = ANY(flags)) AS im,
           count(*) FILTER (WHERE 'day_month_swap' = ANY(flags)) AS dm,
           count(*) FILTER (WHERE 'missing_mother' = ANY(flags)) AS mmo, count(*) FILTER (WHERE 'mother_other' = ANY(flags)) AS mo,
           count(*) FILTER (WHERE birth_date IS NOT NULL AND extract(day FROM birth_date) <= 12 AND extract(day FROM birth_date) <> extract(month FROM birth_date)) AS dm_elig,
           count(*) FILTER (WHERE locale = 'hu' AND (name || coalesce(birth_name, '') || coalesce(mother_name, '') || coalesce(birth_place, '') ~ '[áéíóöőúüűÁÉÍÓÖŐÚÜŰ]' OR 'accents' = ANY(flags))) AS acc_elig,
           count(*) FILTER (WHERE 'nickname' = ANY(flags)) AS nick, count(*) FILTER (WHERE 'second_marriage' = ANY(flags)) AS sm,
           count(*) FILTER (WHERE 'second_given_dropped' = ANY(flags)) AS g2d,
           count(*) FILTER (WHERE locale = 'hu' AND mother_name IS NOT NULL) AS hu_mo,
           count(*) FILTER (WHERE birth_place IS NOT NULL AND NOT 'abbrev_place' = ANY(flags) AND NOT 'place_alias' = ANY(flags) AND length(birth_place) >= 4) AS pt_den,
           count(*) FILTER (WHERE 'place_alias' = ANY(flags) OR birth_place IN (SELECT place FROM lk_place_alias UNION SELECT alias FROM lk_place_alias)) AS pa_den
    FROM lk_person
), c AS (
    SELECT count(*) AS n, count(*) FILTER (WHERE 'missing_city' = ANY(flags)) AS mc, count(*) FILTER (WHERE 'legal_form_dropped' = ANY(flags)) AS lfd,
           count(*) FILTER (WHERE 'tax_missing' = ANY(flags)) AS mt, count(*) FILTER (WHERE 'reg_missing' = ANY(flags)) AS mr,
           count(*) FILTER (WHERE locale = 'hu' AND (name || coalesce(city, '') ~ '[áéíóöőúüűÁÉÍÓÖŐÚÜŰ]' OR 'accents' = ANY(flags))) AS acc_elig
    FROM lk_company
), obs AS (
    SELECT 'person' AS tbl, k AS kind, count(*) AS hits FROM lk_person, unnest(flags) k GROUP BY k
    UNION ALL SELECT 'company', k, count(*) FROM lk_company, unnest(flags) k GROUP BY k
), spec AS (
    SELECT 'person' AS tbl, 'typo' AS kind, 'typo' AS rate_kind, n AS den FROM p
    UNION ALL SELECT 'person', 'accents', 'accents', acc_elig FROM p
    UNION ALL SELECT 'person', 'nickname', 'nickname', n FROM p
    UNION ALL SELECT 'person', 'married_form', 'married_form', round(hu * 0.52 * (SELECT rate FROM lk_corruption_rates WHERE kind = 'married_share'))::bigint FROM p
    UNION ALL SELECT 'person', 'order_swapped', 'order_swapped', n - mf FROM p
    UNION ALL SELECT 'person', 'day_month_swap', 'day_month_swap', dm_elig FROM p
    UNION ALL SELECT 'person', 'year_off', 'year_off', n - md - dm FROM p
    UNION ALL SELECT 'person', 'missing_birth_name', 'missing_birth_name', n FROM p
    UNION ALL SELECT 'person', 'missing_mother', 'missing_mother', n FROM p
    UNION ALL SELECT 'person', 'mother_typo', 'mother_typo', n - mmo - mo FROM p
    UNION ALL SELECT 'person', 'mother_other', 'mother_other', n - mmo FROM p
    UNION ALL SELECT 'person', 'missing_place', 'missing_place', n FROM p
    UNION ALL SELECT 'person', 'missing_date', 'missing_date', n FROM p
    UNION ALL SELECT 'person', 'abbrev_place', 'abbrev_place', n - mp FROM p
    UNION ALL SELECT 'person', 'id_typo', 'id_typo', hu - im FROM p
    UNION ALL SELECT 'person', 'id_missing', 'id_missing', hu FROM p
    -- hard cases: the denominators are estimates from the known shares (women 52 percent of entities, traits as in the header)
    UNION ALL SELECT 'person', 'second_marriage', 'second_marriage', round(n * 0.52 * (SELECT rate FROM lk_corruption_rates WHERE kind = 'second_marriage_share'))::bigint FROM p
    UNION ALL SELECT 'person', 'mother_married_form', 'mother_married_form', hu_mo FROM p
    UNION ALL SELECT 'person', 'hyphenated_family', 'hyphenated_family', round(n * 0.52)::bigint - mf - sm FROM p
    UNION ALL SELECT 'person', 'second_given_dropped', 'second_given_dropped', round(n * (SELECT rate FROM lk_corruption_rates WHERE kind = 'second_given_share'))::bigint FROM p
    UNION ALL SELECT 'person', 'second_given_initial', 'second_given_initial', round(n * (SELECT rate FROM lk_corruption_rates WHERE kind = 'second_given_share'))::bigint - g2d FROM p
    UNION ALL SELECT 'person', 'given_initial', 'given_initial', n - mf - nick FROM p
    UNION ALL SELECT 'person', 'title_noise', 'title_noise', n FROM p
    UNION ALL SELECT 'person', 'place_typo', 'place_typo', pt_den FROM p
    UNION ALL SELECT 'person', 'place_alias', 'place_alias', pa_den FROM p
    UNION ALL SELECT 'company', 'renamed_company', 'company_renamed', n FROM c
    UNION ALL SELECT 'company', 'relocated', 'company_relocated', n - mc FROM c
    UNION ALL SELECT 'company', 'typo', 'typo', n FROM c
    UNION ALL SELECT 'company', 'accents', 'accents', acc_elig FROM c
    UNION ALL SELECT 'company', 'missing_city', 'missing_city', n FROM c
    UNION ALL SELECT 'company', 'abbrev_place', 'abbrev_place', n - mc FROM c
    UNION ALL SELECT 'company', 'legal_form_dropped', 'legal_form_dropped', n FROM c
    UNION ALL SELECT 'company', 'legal_form_changed', 'legal_form_changed', n - lfd FROM c
    UNION ALL SELECT 'company', 'tax_typo', 'id_typo', n - mt FROM c
    UNION ALL SELECT 'company', 'tax_missing', 'id_missing', n FROM c
    UNION ALL SELECT 'company', 'reg_typo', 'id_typo', n - mr FROM c
    UNION ALL SELECT 'company', 'reg_missing', 'id_missing', n FROM c
)
SELECT s.tbl, s.kind, s.den AS denominator, coalesce(o.hits, 0) AS hits,
       round(coalesce(o.hits, 0)::numeric / NULLIF(s.den, 0), 4) AS observed, r.rate AS configured,
       CASE WHEN abs(coalesce(o.hits, 0)::numeric / NULLIF(s.den, 0) - r.rate) <= greatest(0.004, 0.15 * r.rate) THEN 'ok' ELSE 'CHECK' END AS verdict
FROM spec s JOIN lk_corruption_rates r ON r.kind = s.rate_kind LEFT JOIN obs o ON o.tbl = s.tbl AND o.kind = s.kind
ORDER BY s.tbl DESC, s.kind;

\echo == hard negatives: entities and rows per relation (each pair = 2 entities; derived share configured in the header)
SELECT 'person' AS tbl, k AS relation, count(DISTINCT entity_id) AS entities, count(*) AS rows
FROM lk_person, unnest(flags) k WHERE k IN ('twin', 'sibling', 'parent_child', 'namesake') GROUP BY k
UNION ALL
SELECT 'company', k, count(DISTINCT entity_id), count(*) FROM lk_company, unnest(flags) k WHERE k = 'namesake_company' GROUP BY k
ORDER BY 1 DESC, 2;
SELECT round(100.0 * count(DISTINCT entity_id) FILTER (WHERE flags && ARRAY['twin', 'sibling', 'parent_child', 'namesake']) / count(DISTINCT entity_id), 1) AS pct_person_entities_in_a_pair,
       round(100.0 * (SELECT count(DISTINCT entity_id) FROM lk_company WHERE 'namesake_company' = ANY(flags)) / (SELECT count(DISTINCT entity_id) FROM lk_company), 1) AS pct_company_entities_in_a_pair
FROM lk_person;

\echo == name frequency sanity (family name = first token of the birth name of hu persons; expected share of rank 1 = 1 / total weight)
SELECT split_part(birth_name, ' ', 1) AS hu_family_name, count(*) AS n, round(100.0 * count(*) / sum(count(*)) OVER (), 2) AS pct,
       CASE WHEN row_number() OVER (ORDER BY count(*) DESC) = 1 THEN round((100.0 / (SELECT t FROM lk_pool WHERE pool = 'fam_hu'))::numeric, 2) END AS expected_pct_rank1
FROM lk_person WHERE locale = 'hu' AND birth_name IS NOT NULL GROUP BY 1 ORDER BY n DESC LIMIT 5;
SELECT split_part(birth_name, ' ', 2) AS hu_given_name, count(*) AS n, round(100.0 * count(*) / sum(count(*)) OVER (), 2) AS pct
FROM lk_person WHERE locale = 'hu' AND birth_name IS NOT NULL GROUP BY 1 ORDER BY n DESC LIMIT 5;
SELECT birth_place, count(*) AS n, round(100.0 * count(*) / sum(count(*)) OVER (), 2) AS pct
FROM lk_person WHERE locale = 'hu' AND birth_place IS NOT NULL GROUP BY 1 ORDER BY n DESC LIMIT 3;
SELECT (SELECT count(DISTINCT split_part(birth_name, ' ', 1)) FROM lk_person WHERE locale = 'hu') AS distinct_hu_family_names,
       (SELECT cardinality(v) FROM lk_pool WHERE pool = 'fam_hu') AS pool_hu_family, (SELECT cardinality(v) FROM lk_pool WHERE pool = 'gf_hu') AS pool_hu_given_f,
       (SELECT cardinality(v) FROM lk_pool WHERE pool = 'gm_hu') AS pool_hu_given_m, (SELECT cardinality(v) FROM lk_pool WHERE pool = 'place_hu') AS pool_hu_places;
