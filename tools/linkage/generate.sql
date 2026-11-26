-- Synthetic ground-truth generator for the record-linkage demo and benchmark (spec section 8).
--
--   psql -v rows=100000 -v seed=42 -f tools/linkage/generate.sql      (run from the repo root: it \ir-includes pools.sql)
--
-- Creates lk_person, lk_company (+ lk_corruption_rates, the header table). `entity_id` is the truth, `flags` lists the corruptions
-- applied to that row; neither is ever indexed by the library. Plain SQL: one INSERT .. SELECT per table, no PL loop. Same seed =
-- same data. See tools/linkage/README.md.
\set ON_ERROR_STOP on
\if :{?rows}
\else
  \set rows 100000
\endif
\if :{?seed}
\else
  \set seed 42
\endif

\ir pools.sql

-- ---------------------------------------------------------------------------------------------------------------------------
-- header: independent per-variant corruption rates and the structural shares
-- ---------------------------------------------------------------------------------------------------------------------------
DROP TABLE IF EXISTS lk_corruption_rates;
CREATE TABLE lk_corruption_rates (kind text PRIMARY KEY, rate float8 NOT NULL, applies_to text NOT NULL, note text NOT NULL);
INSERT INTO lk_corruption_rates VALUES
  ('typo',               0.15, 'person, company', 'one edit (delete, transpose or substitute) inside the name (company: inside the name without legal form)'),
  ('accents',            0.10, 'hu rows',         'accents removed from name, birth name, mother name, place (flag only when something changed)'),
  ('nickname',           0.10, 'person',          'given name replaced by its nickname (Jani, Pista, Bob) when the pool has one'),
  ('married_form',       0.50, 'married women',   'name becomes Kovácsné or Kovács Jánosné; birth name column keeps the maiden name'),
  ('order_swapped',      0.06, 'person',          'given and family name in the other order'),
  ('day_month_swap',     0.04, 'person',          'birth date day and month swapped (only when both <= 12 and different)'),
  ('year_off',           0.04, 'person',          'birth year +-1'),
  ('missing_birth_name', 0.25, 'person',          'birth name empty'),
  ('missing_mother',     0.15, 'person',          'mother name empty'),
  ('mother_typo',        0.06, 'person',          'one edit (delete, transpose or substitute) inside the mother name (when not empty and not another)'),
  ('mother_other',       0.00, 'person',          'another mother name drawn from the pools (a registration error; off: at 0.02 the person precision fell below the priors at P >= 0.5)'),
  ('missing_place',      0.10, 'person',          'birth place empty'),
  ('missing_date',       0.04, 'person',          'birth date empty'),
  ('missing_city',       0.06, 'company',         'city empty'),
  ('abbrev_place',       0.06, 'person, company', 'place abbreviated (Budapest -> Bp., Debrecen -> Debr.)'),
  ('legal_form_changed', 0.06, 'company',         'Kft. <-> Bt., Zrt. -> Kft., Nyrt. -> Zrt.; Ltd -> LLC -> Inc -> Ltd'),
  ('legal_form_dropped', 0.08, 'company',         'legal form removed from the name'),
  ('id_typo',            0.05, 'rows with ids',   'one digit of the tax id / tax number / registration number changed (checksum then fails)'),
  ('id_missing',         0.12, 'rows with ids',   'id empty'),
  -- structural parameters, same table so a run documents itself
  ('person_share',       0.75, 'param',           'persons / (persons + companies)'),
  ('hu_share',     0.6666667, 'param',            'hu / (hu + en) among entities'),
  ('married_share',      0.40, 'param',           'hu women who are married (entity trait)'),
  ('title_share_hu',     0.04, 'param',           'hu people with a Dr. title (entity trait)'),
  ('title_share_en',     0.03, 'param',           'en people with a Dr title; en men: 3 percent Jr/Sr');

DROP TABLE IF EXISTS pg_temp.lk_h;
CREATE TEMP TABLE lk_h AS
SELECT max(rate) FILTER (WHERE kind = 'typo') AS typo, max(rate) FILTER (WHERE kind = 'accents') AS accents,
       max(rate) FILTER (WHERE kind = 'nickname') AS nickname, max(rate) FILTER (WHERE kind = 'married_form') AS married_form,
       max(rate) FILTER (WHERE kind = 'order_swapped') AS order_swapped, max(rate) FILTER (WHERE kind = 'day_month_swap') AS day_month_swap,
       max(rate) FILTER (WHERE kind = 'year_off') AS year_off, max(rate) FILTER (WHERE kind = 'missing_birth_name') AS missing_birth_name,
       max(rate) FILTER (WHERE kind = 'missing_mother') AS missing_mother, max(rate) FILTER (WHERE kind = 'missing_place') AS missing_place,
       max(rate) FILTER (WHERE kind = 'mother_typo') AS mother_typo, max(rate) FILTER (WHERE kind = 'mother_other') AS mother_other,
       max(rate) FILTER (WHERE kind = 'missing_date') AS missing_date, max(rate) FILTER (WHERE kind = 'missing_city') AS missing_city,
       max(rate) FILTER (WHERE kind = 'abbrev_place') AS abbrev_place, max(rate) FILTER (WHERE kind = 'legal_form_changed') AS lf_changed,
       max(rate) FILTER (WHERE kind = 'legal_form_dropped') AS lf_dropped, max(rate) FILTER (WHERE kind = 'id_typo') AS id_typo,
       max(rate) FILTER (WHERE kind = 'id_missing') AS id_missing, max(rate) FILTER (WHERE kind = 'person_share') AS person_share,
       max(rate) FILTER (WHERE kind = 'hu_share') AS hu_share, max(rate) FILTER (WHERE kind = 'married_share') AS married_share,
       max(rate) FILTER (WHERE kind = 'title_share_hu') AS title_hu, max(rate) FILTER (WHERE kind = 'title_share_en') AS title_en
FROM lk_corruption_rates;

SELECT round(:rows * person_share)::bigint AS np FROM lk_h \gset
SELECT :rows - :np AS nc \gset
-- entities needed: 1 + 0.45 + 0.12 + ... = 1.78 variants per entity on average; 1.5 leaves a wide safety margin, the surplus is cut
SELECT (:np / 1.5)::bigint + 10 AS ep, (:nc / 1.5)::bigint + 10 AS ec \gset
SELECT ((:seed)::bigint % 2000001 - 1000000) / 1000000.0 AS sd \gset

-- ---------------------------------------------------------------------------------------------------------------------------
-- helpers (session-local, pure SQL functions)
-- ---------------------------------------------------------------------------------------------------------------------------
-- index of the Zipf bucket for a uniform r in [0,1)
CREATE OR REPLACE FUNCTION pg_temp.lk_ix(r float8, c float8[], t float8) RETURNS int LANGUAGE sql IMMUTABLE AS
$$ SELECT 1 + width_bucket(r * t, c) $$;
-- one typo: delete / transpose / substitute one inner character (r1 = position, r2 = kind and letter); strings < 4 chars unchanged
CREATE OR REPLACE FUNCTION pg_temp.lk_typo(s text, r1 float8, r2 float8) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT CASE WHEN length(s) < 4 THEN s
               WHEN r2 < 0.34 THEN left(s, p - 1) || substr(s, p + 1)
               WHEN r2 < 0.67 THEN left(s, p - 1) || substr(s, p + 1, 1) || substr(s, p, 1) || substr(s, p + 2)
               ELSE left(s, p - 1) || substr('abcdefghilmnoprstuvz', 1 + floor((r2 - 0.67) / 0.33 * 20)::int, 1) || substr(s, p + 1) END
   FROM (SELECT 2 + floor(r1 * (length(s) - 2))::int AS p) q $$;
-- change one of the first n digits of s (r1 = position, r2 = shift 1..9): a single-digit change always breaks a mod-11 / mod-10 checksum
CREATE OR REPLACE FUNCTION pg_temp.lk_digit_typo(s text, r1 float8, r2 float8, n int) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT left(s, p - 1) || ((substr(s, p, 1)::int + 1 + floor(r2 * 9)::int) % 10)::text || substr(s, p + 1)
   FROM (SELECT 1 + floor(r1 * n)::int AS p) q $$;
-- abbreviation of a place name
CREATE OR REPLACE FUNCTION pg_temp.lk_abbr(s text) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT CASE WHEN s = 'Budapest' THEN 'Bp.' ELSE left(s, 4) || '.' END $$;
-- accents removed (hu)
CREATE OR REPLACE FUNCTION pg_temp.lk_unaccent(s text) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT translate(s, 'áéíóöőúüűÁÉÍÓÖŐÚÜŰ', 'aeiooouuuAEIOOOUUU') $$;

-- ---------------------------------------------------------------------------------------------------------------------------
-- persons
-- ---------------------------------------------------------------------------------------------------------------------------
DROP TABLE IF EXISTS lk_person;
CREATE TABLE lk_person (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    locale      char(2)  NOT NULL,
    name        text,
    birth_name  text,
    mother_name text,
    birth_place text,
    birth_date  date,
    tax_id      text,
    entity_id   bigint   NOT NULL,   -- truth: rows with the same entity_id are the same real person; never indexed by the library
    flags       text[]   NOT NULL    -- truth: corruptions applied to this row
);

SELECT setseed(:sd)::text AS _s \gset
INSERT INTO lk_person (locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags)
WITH
ent AS MATERIALIZED (
    SELECT g.n AS entity_id, x.*
    FROM generate_series(1, :ep) AS g(n)
    CROSS JOIN LATERAL (SELECT random() AS r_loc, random() AS r_sex, random() AS r_fam, random() AS r_gv, random() AS r_pl, random() AS r_bd,
                               random() AS r_mar, random() AS r_hg, random() AS r_ser, random() AS r_title, random() AS r_jr, random() AS r_v,
                               random() AS r_mfam, random() AS r_mg, random() AS r_mfam2, random() AS r_mg2 WHERE g.n > 0) AS x
),
ent2 AS MATERIALIZED (
    SELECT e.entity_id, a.hu, a.fem, b.fam, b.given, b.nick, b.husb, b.mother, b.mother2, b.place,
           (date '1935-01-01' + floor(e.r_bd * (date '2008-12-31' - date '1935-01-01' + 1))::int) AS bd,
           (a.hu AND a.fem AND e.r_mar < h.married_share) AS married,
           CASE WHEN a.hu THEN e.r_title < h.title_hu ELSE e.r_title < h.title_en END AS dr,
           (NOT a.hu AND NOT a.fem AND e.r_jr < 0.03) AS jr, (e.r_jr < 0.018) AS sr,
           CASE WHEN e.r_v < 0.40 THEN 1 WHEN e.r_v < 0.85 THEN 2 WHEN e.r_v < 0.97 THEN 3 ELSE 4 END AS v,
           e.r_ser
    FROM ent e
    CROSS JOIN lk_h h
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'fam_hu') fh
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'fam_en') fe
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'gf_hu') gfh
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'gm_hu') gmh
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'gf_en') gfe
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'gm_en') gme
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'place_hu') plh
    CROSS JOIN (SELECT v, k, c, t FROM lk_pool WHERE pool = 'place_en') ple
    CROSS JOIN LATERAL (SELECT e.r_loc < h.hu_share AS hu, e.r_sex < 0.52 AS fem) a
    CROSS JOIN LATERAL (
        SELECT CASE WHEN a.hu THEN fh.v[pg_temp.lk_ix(e.r_fam, fh.c, fh.t)] ELSE fe.v[pg_temp.lk_ix(e.r_fam, fe.c, fe.t)] END AS fam,
               CASE WHEN a.hu AND a.fem THEN gfh.v[pg_temp.lk_ix(e.r_gv, gfh.c, gfh.t)] WHEN a.hu THEN gmh.v[pg_temp.lk_ix(e.r_gv, gmh.c, gmh.t)]
                    WHEN a.fem THEN gfe.v[pg_temp.lk_ix(e.r_gv, gfe.c, gfe.t)] ELSE gme.v[pg_temp.lk_ix(e.r_gv, gme.c, gme.t)] END AS given,
               CASE WHEN a.hu AND a.fem THEN gfh.k[pg_temp.lk_ix(e.r_gv, gfh.c, gfh.t)] WHEN a.hu THEN gmh.k[pg_temp.lk_ix(e.r_gv, gmh.c, gmh.t)]
                    WHEN a.fem THEN gfe.k[pg_temp.lk_ix(e.r_gv, gfe.c, gfe.t)] ELSE gme.k[pg_temp.lk_ix(e.r_gv, gme.c, gme.t)] END AS nick,
               gmh.v[pg_temp.lk_ix(e.r_hg, gmh.c, gmh.t)] AS husb,
               CASE WHEN a.hu THEN fh.v[pg_temp.lk_ix(e.r_mfam, fh.c, fh.t)] || ' ' || gfh.v[pg_temp.lk_ix(e.r_mg, gfh.c, gfh.t)]
                    ELSE gfe.v[pg_temp.lk_ix(e.r_mg, gfe.c, gfe.t)] || ' ' || fe.v[pg_temp.lk_ix(e.r_mfam, fe.c, fe.t)] END AS mother,
               CASE WHEN a.hu THEN fh.v[pg_temp.lk_ix(e.r_mfam2, fh.c, fh.t)] || ' ' || gfh.v[pg_temp.lk_ix(e.r_mg2, gfh.c, gfh.t)]
                    ELSE gfe.v[pg_temp.lk_ix(e.r_mg2, gfe.c, gfe.t)] || ' ' || fe.v[pg_temp.lk_ix(e.r_mfam2, fe.c, fe.t)] END AS mother2,
               CASE WHEN a.hu THEN plh.v[pg_temp.lk_ix(e.r_pl, plh.c, plh.t)] ELSE ple.v[pg_temp.lk_ix(e.r_pl, ple.c, ple.t)] END AS place
    ) b
),
-- adóazonosító jel: 8, days since 1867-01-01 (5 digits), 3 serial digits, check digit = sum(i * d_i, i = 1..9) mod 11 (10 is never issued: bump digit 9)
ent3 AS MATERIALIZED (
    SELECT e.*, CASE WHEN e.hu THEN p9b || (SELECT sum(i * substr(p9b, i, 1)::int) % 11 FROM generate_series(1, 9) i)::text END AS taxid
    FROM (
        SELECT e2.*, CASE WHEN c9 = 10 THEN overlay(p9 PLACING ((substr(p9, 9, 1)::int + 1) % 10)::text FROM 9 FOR 1) ELSE p9 END AS p9b
        FROM (
            SELECT e1.*, (SELECT sum(i * substr(p9, i, 1)::int) % 11 FROM generate_series(1, 9) i) AS c9
            FROM (SELECT e0.*, '8' || lpad((e0.bd - date '1867-01-01')::text, 5, '0') || lpad(floor(e0.r_ser * 1000)::int::text, 3, '0') AS p9 FROM ent2 e0) e1
        ) e2
    ) e
),
vars AS MATERIALIZED (
    SELECT * FROM (
        SELECT e.*, vn.k, row_number() OVER () AS rn
        FROM ent3 e CROSS JOIN LATERAL generate_series(1, e.v) AS vn(k)
    ) s WHERE rn <= :np
),
vr AS MATERIALIZED (
    SELECT v.*, h.*, x.*
    FROM vars v CROSS JOIN lk_h h
    CROSS JOIN LATERAL (SELECT random() AS q_typo, random() AS q_typo_p, random() AS q_typo_k, random() AS q_acc, random() AS q_nick,
                               random() AS q_mf, random() AS q_mf_form, random() AS q_ord, random() AS q_dm, random() AS q_yr, random() AS q_yr_dir,
                               random() AS q_nbn, random() AS q_nmo, random() AS q_npl, random() AS q_nbd, random() AS q_abbr,
                               random() AS q_idt, random() AS q_idp, random() AS q_idk, random() AS q_idm, random() AS q_shuffle,
                               random() AS q_mt, random() AS q_mtp, random() AS q_mtk, random() AS q_mo WHERE v.rn > 0) x
),
cc AS MATERIALIZED (
    SELECT vr.entity_id, vr.hu, vr.q_shuffle, vr.q_acc, vr.accents, vr.bd, vr.taxid, vr.place, vr.mother, vr.fam, vr.given,
           a.*, ty.a_typo, mo.a_mo, mo.a_mt, mo.mother1,
           CASE WHEN vr.hu THEN CASE WHEN vr.dr THEN 'Dr. ' ELSE '' END || ty.core1
                ELSE CASE WHEN vr.dr THEN 'Dr ' ELSE '' END || ty.core1 || CASE WHEN vr.jr THEN CASE WHEN vr.sr THEN ' Sr' ELSE ' Jr' END ELSE '' END END AS name0,
           CASE WHEN vr.hu THEN vr.fam || ' ' || vr.given ELSE vr.given || ' ' || vr.fam END AS bname0,
           vr.q_yr_dir, vr.q_idt, vr.q_idp, vr.q_idk, vr.id_typo
    FROM vr
    CROSS JOIN LATERAL (
        SELECT (vr.q_nick < vr.nickname AND vr.nick <> '') AS a_nick,
               (vr.married AND vr.q_mf < vr.married_form) AS a_mf,
               (vr.q_nbn < vr.missing_birth_name) AS a_nbn, (vr.q_nmo < vr.missing_mother) AS a_nmo,
               (vr.q_npl < vr.missing_place) AS a_npl, (vr.q_nbd < vr.missing_date) AS a_nd
    ) a0
    CROSS JOIN LATERAL (
        SELECT a0.a_nick, a0.a_mf, a0.a_nbn, a0.a_nmo, a0.a_npl, a0.a_nd,
               (vr.q_ord < vr.order_swapped AND NOT a0.a_mf) AS a_ord,
               (vr.q_abbr < vr.abbrev_place AND NOT a0.a_npl) AS a_abbr,
               (vr.q_dm < vr.day_month_swap AND NOT a0.a_nd AND extract(day FROM vr.bd) <= 12 AND extract(day FROM vr.bd) <> extract(month FROM vr.bd)) AS a_dm,
               (vr.q_yr < vr.year_off AND NOT a0.a_nd AND NOT (vr.q_dm < vr.day_month_swap AND extract(day FROM vr.bd) <= 12 AND extract(day FROM vr.bd) <> extract(month FROM vr.bd))) AS a_yr,
               (vr.hu AND vr.q_idm < vr.id_missing) AS a_idm
    ) a
    CROSS JOIN LATERAL (
        SELECT CASE WHEN a.a_mf THEN CASE WHEN vr.q_mf_form < 0.5 THEN vr.fam || 'né' ELSE vr.fam || ' ' || vr.husb || 'né' END
                    WHEN vr.hu <> a.a_ord THEN vr.fam || ' ' || CASE WHEN a.a_nick THEN vr.nick ELSE vr.given END
                    ELSE CASE WHEN a.a_nick THEN vr.nick ELSE vr.given END || ' ' || vr.fam END AS core0
    ) n
    CROSS JOIN LATERAL (
        SELECT (vr.q_typo < vr.typo AND length(n.core0) >= 4) AS a_typo,
               CASE WHEN vr.q_typo < vr.typo THEN pg_temp.lk_typo(n.core0, vr.q_typo_p, vr.q_typo_k) ELSE n.core0 END AS core1
    ) ty
    -- the mother's name differs within an entity too: a typo, or (rarely) another name altogether, so the trained m of its
    -- "disagree" level has real evidence (without it one typo of a real match cost about -11 bits)
    CROSS JOIN LATERAL (
        SELECT (NOT a.a_nmo AND vr.q_mo < vr.mother_other AND vr.mother2 <> vr.mother) AS a_mo
    ) mo0
    CROSS JOIN LATERAL (
        SELECT mo0.a_mo, (NOT a.a_nmo AND NOT mo0.a_mo AND vr.q_mt < vr.mother_typo) AS a_mt,
               CASE WHEN mo0.a_mo THEN vr.mother2 WHEN NOT a.a_nmo AND vr.q_mt < vr.mother_typo THEN pg_temp.lk_typo(vr.mother, vr.q_mtp, vr.q_mtk) ELSE vr.mother END AS mother1
    ) mo
),
fin AS MATERIALIZED (
    SELECT cc.entity_id, cc.q_shuffle, cc.hu, cc.a_nick, cc.a_mf, cc.a_ord, cc.a_typo, cc.a_nbn, cc.a_nmo, cc.a_npl, cc.a_nd, cc.a_abbr, cc.a_dm, cc.a_yr, cc.a_idm,
           cc.a_mt, cc.a_mo,
           (cc.hu AND NOT cc.a_idm AND cc.q_idt < cc.id_typo) AS a_idt,
           cc.name0 AS name_p, CASE WHEN cc.a_nbn THEN NULL ELSE cc.bname0 END AS bname_p, CASE WHEN cc.a_nmo THEN NULL ELSE cc.mother1 END AS mother_p,
           CASE WHEN cc.a_npl THEN NULL WHEN cc.a_abbr THEN pg_temp.lk_abbr(cc.place) ELSE cc.place END AS place_p,
           CASE WHEN cc.a_nd THEN NULL WHEN cc.a_dm THEN make_date(extract(year FROM cc.bd)::int, extract(day FROM cc.bd)::int, extract(month FROM cc.bd)::int)
                WHEN cc.a_yr THEN (cc.bd + CASE WHEN cc.q_yr_dir < 0.5 THEN interval '-1 year' ELSE interval '1 year' END)::date ELSE cc.bd END AS bd_p,
           cc.taxid, cc.q_acc, cc.accents, cc.q_idp, cc.q_idk
    FROM cc
),
fin2 AS MATERIALIZED (
    SELECT f.*, (f.hu AND f.q_acc < f.accents
                 AND pg_temp.lk_unaccent(coalesce(f.name_p, '') || coalesce(f.bname_p, '') || coalesce(f.mother_p, '') || coalesce(f.place_p, ''))
                  <> coalesce(f.name_p, '') || coalesce(f.bname_p, '') || coalesce(f.mother_p, '') || coalesce(f.place_p, '')) AS a_acc
    FROM fin f
)
SELECT CASE WHEN hu THEN 'hu' ELSE 'en' END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(name_p) ELSE name_p END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(bname_p) ELSE bname_p END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(mother_p) ELSE mother_p END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(place_p) ELSE place_p END,
       bd_p,
       CASE WHEN NOT hu OR a_idm THEN NULL WHEN a_idt THEN pg_temp.lk_digit_typo(taxid, q_idp, q_idk, 10) ELSE taxid END,
       entity_id,
       array_remove(ARRAY[CASE WHEN a_typo THEN 'typo' END, CASE WHEN a_acc THEN 'accents' END, CASE WHEN a_nick THEN 'nickname' END,
                          CASE WHEN a_mf THEN 'married_form' END, CASE WHEN a_ord THEN 'order_swapped' END, CASE WHEN a_dm THEN 'day_month_swap' END,
                          CASE WHEN a_yr THEN 'year_off' END, CASE WHEN a_nbn THEN 'missing_birth_name' END, CASE WHEN a_nmo THEN 'missing_mother' END,
                          CASE WHEN a_npl THEN 'missing_place' END, CASE WHEN a_nd THEN 'missing_date' END, CASE WHEN a_abbr THEN 'abbrev_place' END,
                          CASE WHEN a_idt THEN 'id_typo' END, CASE WHEN a_idm THEN 'id_missing' END,
                          CASE WHEN a_mt THEN 'mother_typo' END, CASE WHEN a_mo THEN 'mother_other' END], NULL)
FROM fin2
ORDER BY q_shuffle;

-- ---------------------------------------------------------------------------------------------------------------------------
-- companies
-- ---------------------------------------------------------------------------------------------------------------------------
DROP TABLE IF EXISTS lk_company;
CREATE TABLE lk_company (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    locale      char(2) NOT NULL,
    name        text,
    tax_number  text,
    reg_number  text,
    city        text,
    entity_id   bigint  NOT NULL,   -- truth, never indexed by the library
    flags       text[]  NOT NULL    -- truth: corruptions applied to this row
);

SELECT setseed(:sd)::text AS _s \gset
INSERT INTO lk_company (locale, name, tax_number, reg_number, city, entity_id, flags)
WITH
ent AS MATERIALIZED (
    SELECT g.n AS entity_id, x.*
    FROM generate_series(1, :ec) AS g(n)
    CROSS JOIN LATERAL (SELECT random() AS r_loc, random() AS r_fam, random() AS r_adj, random() AS r_noun, random() AS r_pat, random() AS r_form,
                               random() AS r_city, random() AS r_tax, random() AS r_vat, random() AS r_cty, random() AS r_court, random() AS r_reg,
                               random() AS r_ein, random() AS r_v WHERE g.n > 0) x
),
ent2 AS MATERIALIZED (
    SELECT e.entity_id, a.hu,
           CASE WHEN a.hu THEN
                    CASE WHEN e.r_pat < 0.40 THEN ah.v[1 + floor(e.r_adj * 30)::int] || ' ' || nh.v[1 + floor(e.r_noun * 30)::int]
                         WHEN e.r_pat < 0.80 THEN fh.v[pg_temp.lk_ix(e.r_fam, fh.c, fh.t)] || ' ' || nh.v[1 + floor(e.r_noun * 30)::int]
                         ELSE fh.v[pg_temp.lk_ix(e.r_fam, fh.c, fh.t)] || ' és Társa' END
                ELSE
                    CASE WHEN e.r_pat < 0.40 THEN ae.v[1 + floor(e.r_adj * 25)::int] || ' ' || ne.v[1 + floor(e.r_noun * 20)::int]
                         WHEN e.r_pat < 0.80 THEN fe.v[pg_temp.lk_ix(e.r_fam, fe.c, fe.t)] || ' ' || ne.v[1 + floor(e.r_noun * 20)::int]
                         ELSE fe.v[pg_temp.lk_ix(e.r_fam, fe.c, fe.t)] || ' & Sons' END END AS base,
           CASE WHEN a.hu THEN CASE WHEN e.r_pat >= 0.80 THEN 'Bt.' WHEN e.r_form < 0.75 THEN 'Kft.' WHEN e.r_form < 0.86 THEN 'Zrt.'
                                    WHEN e.r_form < 0.98 THEN 'Bt.' ELSE 'Nyrt.' END
                ELSE CASE WHEN e.r_form < 0.45 THEN 'Ltd' WHEN e.r_form < 0.75 THEN 'LLC' ELSE 'Inc' END END AS form,
           CASE WHEN a.hu THEN plh.v[pg_temp.lk_ix(e.r_city, plh.c, plh.t)] ELSE ple.v[pg_temp.lk_ix(e.r_city, ple.c, ple.t)] END AS city,
           e.r_tax, e.r_vat, e.r_cty, e.r_court, e.r_reg, e.r_ein,
           (1000000 + floor(e.r_tax * 9000000))::bigint AS n7,
           CASE WHEN e.r_v < 0.40 THEN 1 WHEN e.r_v < 0.85 THEN 2 WHEN e.r_v < 0.97 THEN 3 ELSE 4 END AS v
    FROM ent e
    CROSS JOIN LATERAL (SELECT e.r_loc < (SELECT hu_share FROM lk_h) AS hu) a
    CROSS JOIN (SELECT v FROM lk_pool WHERE pool = 'adj_hu') ah
    CROSS JOIN (SELECT v FROM lk_pool WHERE pool = 'noun_hu') nh
    CROSS JOIN (SELECT v FROM lk_pool WHERE pool = 'adj_en') ae
    CROSS JOIN (SELECT v FROM lk_pool WHERE pool = 'noun_en') ne
    CROSS JOIN (SELECT v, c, t FROM lk_pool WHERE pool = 'fam_hu') fh
    CROSS JOIN (SELECT v, c, t FROM lk_pool WHERE pool = 'fam_en') fe
    CROSS JOIN (SELECT v, c, t FROM lk_pool WHERE pool = 'place_hu') plh
    CROSS JOIN (SELECT v, c, t FROM lk_pool WHERE pool = 'place_en') ple
),
-- hu adószám 8-V-CC: 7 random digits (first 1-9), check digit = (10 - (9,7,3,1,9,7,3 weighted sum) mod 10) mod 10, VAT code 1/2/5, county 02-44 without 21
-- en: EIN NN-NNNNNNN with a valid prefix; UK company number: 8 digits
ent3 AS MATERIALIZED (
    SELECT e.entity_id, e.hu, e.base, e.form, e.city, e.v,
           CASE WHEN e.hu THEN n7::text || ((10 - (9 * (n7 / 1000000 % 10) + 7 * (n7 / 100000 % 10) + 3 * (n7 / 10000 % 10) + (n7 / 1000 % 10)
                                                  + 9 * (n7 / 100 % 10) + 7 * (n7 / 10 % 10) + 3 * (n7 % 10)) % 10) % 10)::text
                          || '-' || CASE WHEN e.r_vat < 0.80 THEN '2' WHEN e.r_vat < 0.95 THEN '1' ELSE '5' END
                          || '-' || lpad((2 + floor(e.r_cty * 42)::int + CASE WHEN 2 + floor(e.r_cty * 42)::int >= 21 THEN 1 ELSE 0 END)::text, 2, '0')
                ELSE lpad((ARRAY[1, 2, 3, 4, 5, 6, 10, 11, 12, 13, 14, 15, 16, 20, 21, 22, 23, 24, 25, 26, 27, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43,
                                 44, 45, 46, 47, 48, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62, 63, 64, 65, 66, 67, 68, 71, 72, 73, 74, 75, 76, 77, 80, 81,
                                 82, 83, 84, 85, 86, 87, 88, 90, 91, 92, 93, 94, 95, 98, 99])[1 + floor(e.r_ein * 81)::int]::text, 2, '0')
                     || '-' || lpad((floor(e.r_tax * 10000000))::bigint::text, 7, '0') END AS taxnum,
           CASE WHEN e.hu THEN lpad(CASE WHEN e.r_court < 0.35 THEN 1 ELSE 1 + floor(e.r_court * 20)::int END::text, 2, '0')
                          || '-' || CASE e.form WHEN 'Kft.' THEN '09' WHEN 'Bt.' THEN '06' ELSE '01' END
                          || '-' || lpad(floor(e.r_reg * 1000000)::int::text, 6, '0')
                ELSE lpad((10000000 + floor(e.r_reg * 89999999))::bigint::text, 8, '0') END AS regnum
    FROM ent2 e
),
vars AS MATERIALIZED (
    SELECT * FROM (
        SELECT e.*, vn.k, row_number() OVER () AS rn
        FROM ent3 e CROSS JOIN LATERAL generate_series(1, e.v) AS vn(k)
    ) s WHERE rn <= :nc
),
vr AS MATERIALIZED (
    SELECT v.entity_id, v.hu, v.base, v.form, v.city, v.taxnum, v.regnum, h.*, x.*
    FROM vars v CROSS JOIN lk_h h
    CROSS JOIN LATERAL (SELECT random() AS q_typo, random() AS q_typo_p, random() AS q_typo_k, random() AS q_acc, random() AS q_ncity,
                               random() AS q_abbr, random() AS q_lfc, random() AS q_lfd, random() AS q_itx, random() AS q_itp, random() AS q_itk,
                               random() AS q_irg, random() AS q_irp, random() AS q_irk, random() AS q_mtx, random() AS q_mrg, random() AS q_shuffle WHERE v.rn > 0) x
),
cc AS MATERIALIZED (
    SELECT vr.*, (vr.q_typo < vr.typo AND length(vr.base) >= 4) AS a_typo,
           (vr.q_lfd < vr.lf_dropped) AS a_lfd,
           (vr.q_lfc < vr.lf_changed AND NOT (vr.q_lfd < vr.lf_dropped)) AS a_lfc,
           (vr.q_ncity < vr.missing_city) AS a_ncity,
           (vr.q_abbr < vr.abbrev_place AND NOT (vr.q_ncity < vr.missing_city)) AS a_abbr,
           (vr.q_mtx < vr.id_missing) AS a_mtx, (vr.q_mrg < vr.id_missing) AS a_mrg,
           (vr.q_itx < vr.id_typo AND NOT (vr.q_mtx < vr.id_missing)) AS a_itx,
           (vr.q_irg < vr.id_typo AND NOT (vr.q_mrg < vr.id_missing)) AS a_irg
    FROM vr
),
fin AS MATERIALIZED (
    SELECT cc.*,
           (CASE WHEN cc.q_typo < cc.typo THEN pg_temp.lk_typo(cc.base, cc.q_typo_p, cc.q_typo_k) ELSE cc.base END)
             || CASE WHEN cc.a_lfd THEN ''
                     WHEN cc.a_lfc THEN ' ' || CASE cc.form WHEN 'Kft.' THEN 'Bt.' WHEN 'Bt.' THEN 'Kft.' WHEN 'Zrt.' THEN 'Kft.' WHEN 'Nyrt.' THEN 'Zrt.'
                                                           WHEN 'Ltd' THEN 'LLC' WHEN 'LLC' THEN 'Inc' ELSE 'Ltd' END
                     ELSE ' ' || cc.form END AS name_p,
           CASE WHEN cc.a_ncity THEN NULL WHEN cc.a_abbr THEN pg_temp.lk_abbr(cc.city) ELSE cc.city END AS city_p
    FROM cc
),
fin2 AS MATERIALIZED (
    SELECT f.*, (f.hu AND f.q_acc < f.accents AND pg_temp.lk_unaccent(f.name_p || coalesce(f.city_p, '')) <> f.name_p || coalesce(f.city_p, '')) AS a_acc
    FROM fin f
)
SELECT CASE WHEN hu THEN 'hu' ELSE 'en' END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(name_p) ELSE name_p END,
       CASE WHEN a_mtx THEN NULL WHEN a_itx THEN CASE WHEN hu THEN pg_temp.lk_digit_typo(taxnum, q_itp, q_itk, 8) ELSE left(taxnum, 3) || pg_temp.lk_digit_typo(right(taxnum, 7), q_itp, q_itk, 7) END ELSE taxnum END,
       CASE WHEN a_mrg THEN NULL WHEN a_irg THEN CASE WHEN hu THEN left(regnum, 6) || pg_temp.lk_digit_typo(right(regnum, 6), q_irp, q_irk, 6) ELSE pg_temp.lk_digit_typo(regnum, q_irp, q_irk, 8) END ELSE regnum END,
       CASE WHEN a_acc THEN pg_temp.lk_unaccent(city_p) ELSE city_p END,
       entity_id,
       array_remove(ARRAY[CASE WHEN a_typo THEN 'typo' END, CASE WHEN a_acc THEN 'accents' END, CASE WHEN a_ncity THEN 'missing_city' END,
                          CASE WHEN a_abbr THEN 'abbrev_place' END, CASE WHEN a_lfc THEN 'legal_form_changed' END,
                          CASE WHEN a_lfd THEN 'legal_form_dropped' END, CASE WHEN a_itx THEN 'tax_typo' END, CASE WHEN a_mtx THEN 'tax_missing' END,
                          CASE WHEN a_irg THEN 'reg_typo' END, CASE WHEN a_mrg THEN 'reg_missing' END], NULL)
FROM fin2
ORDER BY q_shuffle;

ANALYZE lk_person;
ANALYZE lk_company;
