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
-- scale mode (benchmarks, tools/linkage/scale-bench.php): -v scale=1 turns autovacuum off for the load, -v unlogged=1 makes the tables UNLOGGED,
-- and a lk_scale_stats table (skew of the names) is written at the end. Off by default: the output of every existing seed stays byte-identical.
\if :{?scale}
\else
  \set scale 0
\endif
\if :{?unlogged}
\else
  \set unlogged 0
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
  -- hard cases (v1.2 generator): corruptions that blocking on the name cannot survive, and entities that look alike
  ('second_marriage',    0.50, 'women with the trait', 'the variant carries the second husband''s family name (given name kept; birth name kept or empty at random)'),
  ('mother_married_form',0.20, 'hu rows with a mother', 'mother name in married form: Szabóné Kiss Mária instead of Kiss Mária'),
  ('hyphenated_family',  0.05, 'women',           'hyphenated family name: Kovács-Nagy Éva (not together with married_form / second_marriage)'),
  ('second_given_dropped',0.30,'people with a second given name', 'the second given name is missing'),
  ('second_given_initial',0.15,'people with a second given name', 'the second given name as an initial (Kovács János P.)'),
  ('given_initial',      0.03, 'person',          'the given name as an initial (Kovács J.; not together with married_form / nickname)'),
  ('title_noise',        0.06, 'person',          'a title appears (hu: Dr., özv. for women; en: Mr / Ms) or the entity''s Dr. is dropped'),
  ('place_typo',         0.04, 'person',          'one edit inside the birth place (not together with an alias / abbreviation)'),
  ('place_alias',        0.35, 'persons whose place has an alias', 'birth place as an alias / historical name from lk_place_alias (Kolozsvár -> Cluj-Napoca, Budapest -> Óbuda / Budapest III., New York -> NYC)'),
  ('company_renamed',    0.04, 'company',         'renamed after a merger: the legal name changes completely, tax number and registration number stay'),
  ('company_relocated',  0.06, 'company',         'the city changes (relocation); tax number and registration number stay'),
  -- structural parameters, same table so a run documents itself
  ('person_share',       0.75, 'param',           'persons / (persons + companies)'),
  ('hu_share',     0.6666667, 'param',            'hu / (hu + en) among entities'),
  ('married_share',      0.40, 'param',           'hu women who are married (entity trait)'),
  ('title_share_hu',     0.04, 'param',           'hu people with a Dr. title (entity trait)'),
  ('title_share_en',     0.03, 'param',           'en people with a Dr title; en men: 3 percent Jr/Sr'),
  ('second_marriage_share', 0.08, 'param',        'women who have a second husband''s name (entity trait; hu and en)'),
  ('second_given_share', 0.25, 'param',           'people with a second given name (entity trait)'),
  ('generation_marker',  0.60, 'param',           'rows of a Jr/Sr (en) or ifj./id. (hu) person that show the marker; the 3 percent of en men and every parent_child pair carry it'),
  ('hard_negative_share',0.06, 'param',           'persons: share of entities derived from the previous entity as a distinct look-alike (hard negative; both entities of a pair carry the flag)'),
  ('hn_twin',            0.20, 'param',           'hard negative kinds among the derived person entities: twin (same birth date, mother, place, family name; other given name)'),
  ('hn_sibling',         0.30, 'param',           '... sibling (same mother, place and family name; other given name; birth date +-300..2900 days)'),
  ('hn_parent_child',    0.20, 'param',           '... parent_child (same name, Jr/Sr, ifj./id.; birth date 22..34 years apart)'),
  ('hn_namesake',        0.30, 'param',           '... namesake (same name and birth date; other mother, place and tax id)'),
  ('hard_negative_share_company', 0.05, 'param',  'companies: share of entities derived as a namesake (same name, form and city; other tax / registration number)');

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
       max(rate) FILTER (WHERE kind = 'title_share_hu') AS title_hu, max(rate) FILTER (WHERE kind = 'title_share_en') AS title_en,
       max(rate) FILTER (WHERE kind = 'second_marriage') AS sm_rate, max(rate) FILTER (WHERE kind = 'second_marriage_share') AS sm_share,
       max(rate) FILTER (WHERE kind = 'mother_married_form') AS mmf_rate, max(rate) FILTER (WHERE kind = 'hyphenated_family') AS hyph_rate,
       max(rate) FILTER (WHERE kind = 'second_given_share') AS g2_share, max(rate) FILTER (WHERE kind = 'second_given_dropped') AS g2d_rate,
       max(rate) FILTER (WHERE kind = 'second_given_initial') AS g2i_rate, max(rate) FILTER (WHERE kind = 'given_initial') AS gi_rate,
       max(rate) FILTER (WHERE kind = 'title_noise') AS tn_rate, max(rate) FILTER (WHERE kind = 'place_typo') AS pt_rate,
       max(rate) FILTER (WHERE kind = 'place_alias') AS pa_rate, max(rate) FILTER (WHERE kind = 'generation_marker') AS gm_rate,
       max(rate) FILTER (WHERE kind = 'hard_negative_share') AS hn_share, max(rate) FILTER (WHERE kind = 'hn_twin') AS hn_twin,
       max(rate) FILTER (WHERE kind = 'hn_sibling') AS hn_sibling, max(rate) FILTER (WHERE kind = 'hn_parent_child') AS hn_parent_child,
       max(rate) FILTER (WHERE kind = 'hn_namesake') AS hn_namesake, max(rate) FILTER (WHERE kind = 'hard_negative_share_company') AS hn_share_co,
       max(rate) FILTER (WHERE kind = 'company_renamed') AS ren_rate, max(rate) FILTER (WHERE kind = 'company_relocated') AS reloc_rate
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
-- the pool value at index i, or the next one when it equals `avoid`
CREATE OR REPLACE FUNCTION pg_temp.lk_pick(v text[], i int, avoid text) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT CASE WHEN v[i] = avoid THEN v[i % cardinality(v) + 1] ELSE v[i] END $$;
-- accents removed (hu)
CREATE OR REPLACE FUNCTION pg_temp.lk_unaccent(s text) RETURNS text LANGUAGE sql IMMUTABLE AS
$$ SELECT translate(s, 'áéíóöőúüűÁÉÍÓÖŐÚÜŰ', 'aeiooouuuAEIOOOUUU') $$;

-- ---------------------------------------------------------------------------------------------------------------------------
-- persons
-- ---------------------------------------------------------------------------------------------------------------------------
-- Hard negatives: entity n is DERIVED from entity n-1 (its ORIGINAL) with probability hard_negative_share (never two in a row): the derived
-- entity reuses the original's random draws for the attributes the relation shares (twin: birth date, mother, place, family name, sex;
-- sibling: mother, place, family name, sex, birth date +-300..2900 days; parent_child: family name, given name, sex, birth date +-22..34
-- years, the younger one gets Jr / ifj., the elder Sr / id.; namesake: family name, given name, sex, birth date). Both entities of a pair
-- carry the relation as a flag on every row; they are distinct entities (own entity_id, own tax id serial).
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
    flags       text[]   NOT NULL    -- truth: corruptions applied to this row and the hard-negative relation of its entity
);
\if :scale
  ALTER TABLE lk_person SET (autovacuum_enabled = false);
\endif
\if :unlogged
  ALTER TABLE lk_person SET UNLOGGED;
\endif

SELECT setseed(:sd)::text AS _s \gset
INSERT INTO lk_person (locale, name, birth_name, mother_name, birth_place, birth_date, tax_id, entity_id, flags)
WITH
ent_raw AS MATERIALIZED (
    SELECT g.n AS entity_id, x.*
    FROM generate_series(1, :ep) AS g(n)
    CROSS JOIN LATERAL (SELECT random() AS r_loc, random() AS r_sex, random() AS r_fam, random() AS r_gv, random() AS r_pl, random() AS r_bd,
                               random() AS r_mar, random() AS r_hg, random() AS r_ser, random() AS r_title, random() AS r_jr, random() AS r_v,
                               random() AS r_mfam, random() AS r_mg, random() AS r_mfam2, random() AS r_mg2,
                               random() AS r_fam2, random() AS r_smt, random() AS r_g2, random() AS r_has2, random() AS r_hn, random() AS r_hk,
                               random() AS r_dbd, random() AS r_dsg WHERE g.n > 0) AS x
),
-- the previous / next entity's draws (the original of a derived entity, the successor of an original)
entw AS MATERIALIZED (
    SELECT r.*, lag(r_hn) OVER w AS p_hn, lead(r_hn) OVER w AS l_hn, lead(r_hk) OVER w AS l_hk,
           lag(r_loc) OVER w AS p_loc, lag(r_sex) OVER w AS p_sex, lag(r_fam) OVER w AS p_fam, lag(r_gv) OVER w AS p_gv, lag(r_pl) OVER w AS p_pl,
           lag(r_bd) OVER w AS p_bd, lag(r_mfam) OVER w AS p_mfam, lag(r_mg) OVER w AS p_mg, lag(r_mfam2) OVER w AS p_mfam2, lag(r_mg2) OVER w AS p_mg2
    FROM ent_raw r WINDOW w AS (ORDER BY entity_id)
),
ent AS MATERIALIZED (
    SELECT e.entity_id, e.r_mar, e.r_hg, e.r_ser, e.r_title, e.r_jr, e.r_v, e.r_fam2, e.r_smt, e.r_g2, e.r_has2, e.r_dbd, e.r_dsg,
           e.p_gv AS r_gvo, k.is_d, k.hn,
           CASE WHEN k.is_d THEN e.p_loc ELSE e.r_loc END AS r_loc, CASE WHEN k.is_d THEN e.p_sex ELSE e.r_sex END AS r_sex,
           CASE WHEN k.is_d THEN e.p_fam ELSE e.r_fam END AS r_fam, CASE WHEN k.is_d THEN e.p_bd ELSE e.r_bd END AS r_bd,
           CASE WHEN k.is_d AND k.hn IN ('parent_child', 'namesake') THEN e.p_gv ELSE e.r_gv END AS r_gv,
           CASE WHEN k.is_d AND k.hn IN ('twin', 'sibling') THEN e.p_pl ELSE e.r_pl END AS r_pl,
           CASE WHEN k.is_d AND k.hn IN ('twin', 'sibling') THEN e.p_mfam ELSE e.r_mfam END AS r_mfam,
           CASE WHEN k.is_d AND k.hn IN ('twin', 'sibling') THEN e.p_mg ELSE e.r_mg END AS r_mg,
           CASE WHEN k.is_d AND k.hn IN ('twin', 'sibling') THEN e.p_mfam2 ELSE e.r_mfam2 END AS r_mfam2,
           CASE WHEN k.is_d AND k.hn IN ('twin', 'sibling') THEN e.p_mg2 ELSE e.r_mg2 END AS r_mg2
    FROM entw e CROSS JOIN lk_h h
    CROSS JOIN LATERAL (SELECT (e.r_hn < h.hn_share AND coalesce(e.p_hn, 1) >= h.hn_share) AS is_d,
                               (e.r_hn >= h.hn_share AND coalesce(e.l_hn, 1) < h.hn_share) AS is_o) d
    CROSS JOIN LATERAL (SELECT CASE WHEN d.is_d THEN e.r_hk WHEN d.is_o THEN e.l_hk END AS kk) kk
    CROSS JOIN LATERAL (SELECT d.is_d, CASE WHEN kk.kk IS NULL THEN NULL WHEN kk.kk < h.hn_twin THEN 'twin' WHEN kk.kk < h.hn_twin + h.hn_sibling THEN 'sibling'
                                            WHEN kk.kk < h.hn_twin + h.hn_sibling + h.hn_parent_child THEN 'parent_child' ELSE 'namesake' END AS hn) k
),
ent2 AS MATERIALIZED (
    SELECT e.entity_id, a.hu, a.fem, b0.fam, b3.given, b3.nick, b3.given2, b3.fam2, b3.husb, b3.mother, b3.mother2, b3.place, e.hn,
           (date '1935-01-01' + floor(e.r_bd * (date '2008-12-31' - date '1935-01-01' + 1))::int
            + CASE WHEN e.is_d AND e.hn = 'sibling' THEN (CASE WHEN e.r_dsg < 0.5 THEN -1 ELSE 1 END) * (300 + floor(e.r_dbd * 2600)::int)
                   WHEN e.is_d AND e.hn = 'parent_child' THEN (CASE WHEN e.r_bd < 0.55 THEN 1 ELSE -1 END) * (22 + floor(e.r_dbd * 13)::int) * 365
                   ELSE 0 END) AS bd,
           (a.hu AND a.fem AND e.r_mar < h.married_share) AS married, (a.fem AND e.r_smt < h.sm_share) AS smt,
           CASE WHEN a.hu THEN e.r_title < h.title_hu ELSE e.r_title < h.title_en END AS dr,
           -- generation marker (males only): the younger one of a parent_child pair is jr, the elder sr; otherwise 3 percent of en men
           CASE WHEN e.hn = 'parent_child' THEN CASE WHEN a.fem THEN NULL WHEN e.is_d = (e.r_bd < 0.55) THEN 'jr' ELSE 'sr' END
                WHEN NOT a.hu AND NOT a.fem AND e.r_jr < 0.03 THEN CASE WHEN e.r_jr < 0.018 THEN 'sr' ELSE 'jr' END END AS gen,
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
        SELECT CASE WHEN a.hu AND a.fem THEN gfh.v WHEN a.hu THEN gmh.v WHEN a.fem THEN gfe.v ELSE gme.v END AS gv,
               CASE WHEN a.hu AND a.fem THEN gfh.k WHEN a.hu THEN gmh.k WHEN a.fem THEN gfe.k ELSE gme.k END AS gk,
               CASE WHEN a.hu AND a.fem THEN gfh.c WHEN a.hu THEN gmh.c WHEN a.fem THEN gfe.c ELSE gme.c END AS gc,
               CASE WHEN a.hu AND a.fem THEN gfh.t WHEN a.hu THEN gmh.t WHEN a.fem THEN gfe.t ELSE gme.t END AS gt,
               CASE WHEN a.hu THEN fh.v ELSE fe.v END AS fv, CASE WHEN a.hu THEN fh.c ELSE fe.c END AS fc, CASE WHEN a.hu THEN fh.t ELSE fe.t END AS ft,
               CASE WHEN a.hu THEN plh.v ELSE ple.v END AS pv, CASE WHEN a.hu THEN plh.c ELSE ple.c END AS pc, CASE WHEN a.hu THEN plh.t ELSE ple.t END AS pt
    ) p
    CROSS JOIN LATERAL (
        SELECT p.fv[pg_temp.lk_ix(e.r_fam, p.fc, p.ft)] AS fam, pg_temp.lk_ix(e.r_gv, p.gc, p.gt) AS gix0, pg_temp.lk_ix(e.r_gvo, p.gc, p.gt) AS gixo,
               pg_temp.lk_ix(e.r_g2, p.gc, p.gt) AS g2ix0, cardinality(p.gv) AS gn
    ) b0
    -- twins and siblings must not share the given name (the Zipf draw would coincide for the common names): take the next one
    CROSS JOIN LATERAL (SELECT CASE WHEN e.is_d AND e.hn IN ('twin', 'sibling') AND b0.gix0 = b0.gixo THEN b0.gix0 % b0.gn + 1 ELSE b0.gix0 END AS gix) b1
    CROSS JOIN LATERAL (SELECT CASE WHEN b0.g2ix0 = b1.gix THEN b0.g2ix0 % b0.gn + 1 ELSE b0.g2ix0 END AS g2ix) b2
    CROSS JOIN LATERAL (
        SELECT p.gv[b1.gix] AS given, p.gk[b1.gix] AS nick,
               CASE WHEN e.r_has2 < h.g2_share THEN p.gv[b2.g2ix] ELSE '' END AS given2,
               pg_temp.lk_pick(p.fv, pg_temp.lk_ix(e.r_fam2, p.fc, p.ft), b0.fam) AS fam2,
               gmh.v[pg_temp.lk_ix(e.r_hg, gmh.c, gmh.t)] AS husb,
               CASE WHEN a.hu THEN fh.v[pg_temp.lk_ix(e.r_mfam, fh.c, fh.t)] || ' ' || gfh.v[pg_temp.lk_ix(e.r_mg, gfh.c, gfh.t)]
                    ELSE gfe.v[pg_temp.lk_ix(e.r_mg, gfe.c, gfe.t)] || ' ' || fe.v[pg_temp.lk_ix(e.r_mfam, fe.c, fe.t)] END AS mother,
               CASE WHEN a.hu THEN fh.v[pg_temp.lk_ix(e.r_mfam2, fh.c, fh.t)] || ' ' || gfh.v[pg_temp.lk_ix(e.r_mg2, gfh.c, gfh.t)]
                    ELSE gfe.v[pg_temp.lk_ix(e.r_mg2, gfe.c, gfe.t)] || ' ' || fe.v[pg_temp.lk_ix(e.r_mfam2, fe.c, fe.t)] END AS mother2,
               p.pv[pg_temp.lk_ix(e.r_pl, p.pc, p.pt)] AS place
    ) b3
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
                               random() AS q_mt, random() AS q_mtp, random() AS q_mtk, random() AS q_mo,
                               random() AS q_sm, random() AS q_smb, random() AS q_mmf, random() AS q_mhf, random() AS q_hy, random() AS q_hyo,
                               random() AS q_g2d, random() AS q_g2i, random() AS q_gi, random() AS q_tn, random() AS q_tnk,
                               random() AS q_pt, random() AS q_ptp, random() AS q_ptk, random() AS q_ali, random() AS q_alix, random() AS q_gm WHERE v.rn > 0) x
),
cc AS MATERIALIZED (
    SELECT vr.entity_id, vr.hu, vr.hn, vr.q_shuffle, vr.q_acc, vr.accents, vr.bd, vr.taxid, vr.place, vr.q_yr_dir, vr.q_idt, vr.q_idp, vr.q_idk, vr.id_typo,
           vr.q_smb, vr.q_ptp, vr.q_ptk,
           a.*, g2.a_g2i, ty.a_typo, mo.a_mo, mo.a_mt, mo2.a_mmf, mo2.mother1, al.a_ali, pt.a_pt,
           pa.aliases[1 + floor(vr.q_alix * cardinality(pa.aliases))::int] AS alias_v,
           tt.pref || ty.core1 || tt.suff AS name0,
           CASE WHEN vr.hu THEN vr.fam || ' ' || vr.given || CASE WHEN vr.given2 <> '' THEN ' ' || vr.given2 ELSE '' END
                ELSE vr.given || CASE WHEN vr.given2 <> '' THEN ' ' || vr.given2 ELSE '' END || ' ' || vr.fam END AS bname0
    FROM vr
    LEFT JOIN (SELECT place AS pl, array_agg(alias ORDER BY ord) AS aliases FROM lk_place_alias GROUP BY place) pa ON pa.pl = vr.place
    CROSS JOIN (SELECT v, c, t FROM lk_pool WHERE pool = 'fam_hu') fhm
    -- second marriage first: it takes the married form's place (the new surname is the husband's)
    CROSS JOIN LATERAL (SELECT (vr.smt AND vr.q_sm < vr.sm_rate) AS a_sm) a00
    CROSS JOIN LATERAL (
        SELECT (vr.q_nick < vr.nickname AND vr.nick <> '') AS a_nick,
               (vr.married AND vr.q_mf < vr.married_form AND NOT a00.a_sm) AS a_mf,
               (vr.q_nbn < vr.missing_birth_name) AS a_nbn, (vr.q_nmo < vr.missing_mother) AS a_nmo,
               (vr.q_npl < vr.missing_place) AS a_npl, (vr.q_nbd < vr.missing_date) AS a_nd
    ) a0
    CROSS JOIN LATERAL (
        SELECT a00.a_sm, a0.a_nick, a0.a_mf, a0.a_nbn, a0.a_nmo, a0.a_npl, a0.a_nd,
               (vr.q_ord < vr.order_swapped AND NOT a0.a_mf) AS a_ord,
               (vr.q_abbr < vr.abbrev_place AND NOT a0.a_npl) AS a_abbr,
               (vr.q_dm < vr.day_month_swap AND NOT a0.a_nd AND extract(day FROM vr.bd) <= 12 AND extract(day FROM vr.bd) <> extract(month FROM vr.bd)) AS a_dm,
               (vr.q_yr < vr.year_off AND NOT a0.a_nd AND NOT (vr.q_dm < vr.day_month_swap AND extract(day FROM vr.bd) <= 12 AND extract(day FROM vr.bd) <> extract(month FROM vr.bd))) AS a_yr,
               (vr.hu AND vr.q_idm < vr.id_missing) AS a_idm,
               (vr.fem AND NOT a0.a_mf AND NOT a00.a_sm AND vr.q_hy < vr.hyph_rate) AS a_hy,
               (NOT a0.a_mf AND NOT a0.a_nick AND vr.q_gi < vr.gi_rate) AS a_gi,
               (vr.given2 <> '' AND vr.q_g2d < vr.g2d_rate) AS a_g2d,
               (vr.q_tn < vr.tn_rate) AS a_tn,
               (vr.gen IS NOT NULL AND vr.q_gm < vr.gm_rate) AS a_gm
    ) a
    CROSS JOIN LATERAL (SELECT (vr.given2 <> '' AND NOT a.a_g2d AND vr.q_g2i < vr.g2i_rate) AS a_g2i) g2
    CROSS JOIN LATERAL (
        SELECT CASE WHEN a.a_sm THEN vr.fam2
                    WHEN a.a_hy THEN CASE WHEN vr.q_hyo < 0.5 THEN vr.fam || '-' || vr.fam2 ELSE vr.fam2 || '-' || vr.fam END
                    ELSE vr.fam END AS famu,
               CASE WHEN a.a_gi THEN left(vr.given, 1) || '.' WHEN a.a_nick THEN vr.nick ELSE vr.given END
                 || CASE WHEN vr.given2 = '' OR a.a_g2d THEN '' WHEN g2.a_g2i THEN ' ' || left(vr.given2, 1) || '.' ELSE ' ' || vr.given2 END AS gpart
    ) fm
    CROSS JOIN LATERAL (
        SELECT CASE WHEN a.a_mf THEN CASE WHEN vr.q_mf_form < 0.5 THEN vr.fam || 'né' ELSE vr.fam || ' ' || vr.husb || 'né' END
                    WHEN vr.hu <> a.a_ord THEN fm.famu || ' ' || fm.gpart
                    ELSE fm.gpart || ' ' || fm.famu END AS core0
    ) n
    CROSS JOIN LATERAL (
        SELECT (vr.q_typo < vr.typo AND length(n.core0) >= 4) AS a_typo,
               CASE WHEN vr.q_typo < vr.typo THEN pg_temp.lk_typo(n.core0, vr.q_typo_p, vr.q_typo_k) ELSE n.core0 END AS core1
    ) ty
    -- title noise: a title appears (Dr., özv. for a widow, Mr / Ms) or the Dr. of the entity is dropped; the generation marker (ifj. / id., Jr / Sr) is
    -- shown on some of the rows only
    CROSS JOIN LATERAL (
        SELECT CASE WHEN a.a_tn THEN CASE WHEN vr.dr THEN '' WHEN vr.hu THEN CASE WHEN vr.fem AND vr.q_tnk < 0.5 THEN 'özv. ' ELSE 'Dr. ' END
                                          ELSE CASE WHEN vr.fem THEN 'Ms ' ELSE 'Mr ' END END
                    WHEN vr.dr THEN CASE WHEN vr.hu THEN 'Dr. ' ELSE 'Dr ' END ELSE '' END
               || CASE WHEN a.a_gm AND vr.hu THEN CASE WHEN vr.gen = 'jr' THEN 'ifj. ' ELSE 'id. ' END ELSE '' END AS pref,
               CASE WHEN a.a_gm AND NOT vr.hu THEN CASE WHEN vr.gen = 'sr' THEN ' Sr' ELSE ' Jr' END ELSE '' END AS suff
    ) tt
    -- the mother's name differs within an entity too: a typo, or (rarely) another name altogether, so the trained m of its
    -- "disagree" level has real evidence (without it one typo of a real match cost about -11 bits)
    CROSS JOIN LATERAL (
        SELECT (NOT a.a_nmo AND vr.q_mo < vr.mother_other AND vr.mother2 <> vr.mother) AS a_mo
    ) mo0
    CROSS JOIN LATERAL (
        SELECT mo0.a_mo, (NOT a.a_nmo AND NOT mo0.a_mo AND vr.q_mt < vr.mother_typo) AS a_mt,
               CASE WHEN mo0.a_mo THEN vr.mother2 WHEN NOT a.a_nmo AND vr.q_mt < vr.mother_typo THEN pg_temp.lk_typo(vr.mother, vr.q_mtp, vr.q_mtk) ELSE vr.mother END AS mother1
    ) mo
    -- the mother in her married form: "Szabóné Kiss Mária" instead of "Kiss Mária" (hu)
    CROSS JOIN LATERAL (
        SELECT (vr.hu AND NOT a.a_nmo AND vr.q_mmf < vr.mmf_rate) AS a_mmf,
               CASE WHEN vr.hu AND NOT a.a_nmo AND vr.q_mmf < vr.mmf_rate THEN fhm.v[pg_temp.lk_ix(vr.q_mhf, fhm.c, fhm.t)] || 'né ' || mo.mother1 ELSE mo.mother1 END AS mother1
    ) mo2
    -- birth place: an alias / historical name (not together with the abbreviation), else a typo
    CROSS JOIN LATERAL (SELECT (NOT a.a_npl AND NOT a.a_abbr AND pa.aliases IS NOT NULL AND vr.q_ali < vr.pa_rate) AS a_ali) al
    CROSS JOIN LATERAL (SELECT (NOT a.a_npl AND NOT a.a_abbr AND NOT al.a_ali AND length(vr.place) >= 4 AND vr.q_pt < vr.pt_rate) AS a_pt) pt
),
fin AS MATERIALIZED (
    SELECT cc.entity_id, cc.hn, cc.q_shuffle, cc.hu,
           cc.a_nick, cc.a_mf, cc.a_ord, cc.a_typo, cc.a_nbn, cc.a_nmo, cc.a_npl, cc.a_nd, cc.a_abbr, cc.a_dm, cc.a_yr, cc.a_idm, cc.a_mt, cc.a_mo,
           cc.a_sm, cc.a_hy, cc.a_gi, cc.a_g2d, cc.a_g2i, cc.a_tn, cc.a_gm, cc.a_mmf, cc.a_ali, cc.a_pt,
           (cc.hu AND NOT cc.a_idm AND cc.q_idt < cc.id_typo) AS a_idt,
           cc.name0 AS name_p,
           CASE WHEN cc.a_nbn OR (cc.a_sm AND cc.q_smb < 0.5) THEN NULL ELSE cc.bname0 END AS bname_p,
           CASE WHEN cc.a_nmo THEN NULL ELSE cc.mother1 END AS mother_p,
           CASE WHEN cc.a_npl THEN NULL WHEN cc.a_ali THEN cc.alias_v WHEN cc.a_abbr THEN pg_temp.lk_abbr(cc.place)
                WHEN cc.a_pt THEN pg_temp.lk_typo(cc.place, cc.q_ptp, cc.q_ptk) ELSE cc.place END AS place_p,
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
                          CASE WHEN a_mt THEN 'mother_typo' END, CASE WHEN a_mo THEN 'mother_other' END,
                          CASE WHEN a_sm THEN 'second_marriage' END, CASE WHEN a_mmf THEN 'mother_married_form' END, CASE WHEN a_hy THEN 'hyphenated_family' END,
                          CASE WHEN a_g2d THEN 'second_given_dropped' END, CASE WHEN a_g2i THEN 'second_given_initial' END, CASE WHEN a_gi THEN 'given_initial' END,
                          CASE WHEN a_tn THEN 'title_noise' END, CASE WHEN a_gm THEN 'generation_marker' END, CASE WHEN a_pt THEN 'place_typo' END,
                          CASE WHEN a_ali THEN 'place_alias' END, hn], NULL)
FROM fin2
ORDER BY q_shuffle;

-- ---------------------------------------------------------------------------------------------------------------------------
-- companies
-- ---------------------------------------------------------------------------------------------------------------------------
-- Hard negatives: entity n is DERIVED from entity n-1 with probability hard_negative_share_company (never two in a row): the same name
-- pattern, legal form and city, but its own tax number and registration number ("namesake_company" on every row of both entities).
DROP TABLE IF EXISTS lk_company;
CREATE TABLE lk_company (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    locale      char(2) NOT NULL,
    name        text,
    tax_number  text,
    reg_number  text,
    city        text,
    entity_id   bigint  NOT NULL,   -- truth, never indexed by the library
    flags       text[]  NOT NULL    -- truth: corruptions applied to this row and the hard-negative relation of its entity
);
\if :scale
  ALTER TABLE lk_company SET (autovacuum_enabled = false);
\endif
\if :unlogged
  ALTER TABLE lk_company SET UNLOGGED;
\endif

SELECT setseed(:sd)::text AS _s \gset
INSERT INTO lk_company (locale, name, tax_number, reg_number, city, entity_id, flags)
WITH
ent_raw AS MATERIALIZED (
    SELECT g.n AS entity_id, x.*
    FROM generate_series(1, :ec) AS g(n)
    CROSS JOIN LATERAL (SELECT random() AS r_loc, random() AS r_fam, random() AS r_adj, random() AS r_noun, random() AS r_pat, random() AS r_form,
                               random() AS r_city, random() AS r_tax, random() AS r_vat, random() AS r_cty, random() AS r_court, random() AS r_reg,
                               random() AS r_ein, random() AS r_v, random() AS r_adj2, random() AS r_noun2, random() AS r_city2, random() AS r_hn WHERE g.n > 0) x
),
entw AS MATERIALIZED (
    SELECT r.*, lag(r_hn) OVER w AS p_hn, lead(r_hn) OVER w AS l_hn,
           lag(r_loc) OVER w AS p_loc, lag(r_fam) OVER w AS p_fam, lag(r_adj) OVER w AS p_adj, lag(r_noun) OVER w AS p_noun,
           lag(r_pat) OVER w AS p_pat, lag(r_form) OVER w AS p_form, lag(r_city) OVER w AS p_city
    FROM ent_raw r WINDOW w AS (ORDER BY entity_id)
),
ent AS MATERIALIZED (
    SELECT e.entity_id, e.r_tax, e.r_vat, e.r_cty, e.r_court, e.r_reg, e.r_ein, e.r_v, e.r_adj2, e.r_noun2, e.r_city2,
           k.is_d, (k.is_d OR k.is_o) AS nn,
           CASE WHEN k.is_d THEN e.p_loc ELSE e.r_loc END AS r_loc, CASE WHEN k.is_d THEN e.p_fam ELSE e.r_fam END AS r_fam,
           CASE WHEN k.is_d THEN e.p_adj ELSE e.r_adj END AS r_adj, CASE WHEN k.is_d THEN e.p_noun ELSE e.r_noun END AS r_noun,
           CASE WHEN k.is_d THEN e.p_pat ELSE e.r_pat END AS r_pat, CASE WHEN k.is_d THEN e.p_form ELSE e.r_form END AS r_form,
           CASE WHEN k.is_d THEN e.p_city ELSE e.r_city END AS r_city
    FROM entw e CROSS JOIN lk_h h
    CROSS JOIN LATERAL (SELECT (e.r_hn < h.hn_share_co AND coalesce(e.p_hn, 1) >= h.hn_share_co) AS is_d,
                               (e.r_hn >= h.hn_share_co AND coalesce(e.l_hn, 1) < h.hn_share_co) AS is_o) k
),
ent2 AS MATERIALIZED (
    SELECT e.entity_id, a.hu, e.nn,
           CASE WHEN a.hu THEN
                    CASE WHEN e.r_pat < 0.40 THEN ah.v[1 + floor(e.r_adj * 30)::int] || ' ' || nh.v[1 + floor(e.r_noun * 30)::int]
                         WHEN e.r_pat < 0.80 THEN fh.v[pg_temp.lk_ix(e.r_fam, fh.c, fh.t)] || ' ' || nh.v[1 + floor(e.r_noun * 30)::int]
                         ELSE fh.v[pg_temp.lk_ix(e.r_fam, fh.c, fh.t)] || ' és Társa' END
                ELSE
                    CASE WHEN e.r_pat < 0.40 THEN ae.v[1 + floor(e.r_adj * 25)::int] || ' ' || ne.v[1 + floor(e.r_noun * 20)::int]
                         WHEN e.r_pat < 0.80 THEN fe.v[pg_temp.lk_ix(e.r_fam, fe.c, fe.t)] || ' ' || ne.v[1 + floor(e.r_noun * 20)::int]
                         ELSE fe.v[pg_temp.lk_ix(e.r_fam, fe.c, fe.t)] || ' & Sons' END END AS base,
           -- the name after a merger: a completely different one (adjective + noun), the same legal form
           CASE WHEN a.hu THEN ah.v[1 + floor(e.r_adj2 * 30)::int] || ' ' || nh.v[1 + floor(e.r_noun2 * 30)::int]
                ELSE ae.v[1 + floor(e.r_adj2 * 25)::int] || ' ' || ne.v[1 + floor(e.r_noun2 * 20)::int] END AS base2,
           CASE WHEN a.hu THEN CASE WHEN e.r_pat >= 0.80 THEN 'Bt.' WHEN e.r_form < 0.75 THEN 'Kft.' WHEN e.r_form < 0.86 THEN 'Zrt.'
                                    WHEN e.r_form < 0.98 THEN 'Bt.' ELSE 'Nyrt.' END
                ELSE CASE WHEN e.r_form < 0.45 THEN 'Ltd' WHEN e.r_form < 0.75 THEN 'LLC' ELSE 'Inc' END END AS form,
           CASE WHEN a.hu THEN plh.v[pg_temp.lk_ix(e.r_city, plh.c, plh.t)] ELSE ple.v[pg_temp.lk_ix(e.r_city, ple.c, ple.t)] END AS city,
           -- the relocation target (another place of the same pool)
           CASE WHEN a.hu THEN pg_temp.lk_pick(plh.v, pg_temp.lk_ix(e.r_city2, plh.c, plh.t), plh.v[pg_temp.lk_ix(e.r_city, plh.c, plh.t)])
                ELSE pg_temp.lk_pick(ple.v, pg_temp.lk_ix(e.r_city2, ple.c, ple.t), ple.v[pg_temp.lk_ix(e.r_city, ple.c, ple.t)]) END AS city2,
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
    SELECT e.entity_id, e.hu, e.nn, e.base, e.base2, e.form, e.city, e.city2, e.v,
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
    SELECT v.entity_id, v.hu, v.nn, v.base, v.base2, v.form, v.city, v.city2, v.taxnum, v.regnum, h.*, x.*
    FROM vars v CROSS JOIN lk_h h
    CROSS JOIN LATERAL (SELECT random() AS q_typo, random() AS q_typo_p, random() AS q_typo_k, random() AS q_acc, random() AS q_ncity,
                               random() AS q_abbr, random() AS q_lfc, random() AS q_lfd, random() AS q_itx, random() AS q_itp, random() AS q_itk,
                               random() AS q_irg, random() AS q_irp, random() AS q_irk, random() AS q_mtx, random() AS q_mrg, random() AS q_shuffle,
                               random() AS q_ren, random() AS q_reloc WHERE v.rn > 0) x
),
cc AS MATERIALIZED (
    SELECT vr.*, (vr.q_ren < vr.ren_rate) AS a_ren,
           (vr.q_reloc < vr.reloc_rate AND NOT (vr.q_ncity < vr.missing_city)) AS a_reloc,
           (vr.q_typo < vr.typo AND length(CASE WHEN vr.q_ren < vr.ren_rate THEN vr.base2 ELSE vr.base END) >= 4) AS a_typo,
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
           (CASE WHEN cc.q_typo < cc.typo THEN pg_temp.lk_typo(CASE WHEN cc.a_ren THEN cc.base2 ELSE cc.base END, cc.q_typo_p, cc.q_typo_k)
                 WHEN cc.a_ren THEN cc.base2 ELSE cc.base END)
             || CASE WHEN cc.a_lfd THEN ''
                     WHEN cc.a_lfc THEN ' ' || CASE cc.form WHEN 'Kft.' THEN 'Bt.' WHEN 'Bt.' THEN 'Kft.' WHEN 'Zrt.' THEN 'Kft.' WHEN 'Nyrt.' THEN 'Zrt.'
                                                           WHEN 'Ltd' THEN 'LLC' WHEN 'LLC' THEN 'Inc' ELSE 'Ltd' END
                     ELSE ' ' || cc.form END AS name_p,
           CASE WHEN cc.a_ncity THEN NULL WHEN cc.a_abbr THEN pg_temp.lk_abbr(CASE WHEN cc.a_reloc THEN cc.city2 ELSE cc.city END)
                WHEN cc.a_reloc THEN cc.city2 ELSE cc.city END AS city_p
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
                          CASE WHEN a_irg THEN 'reg_typo' END, CASE WHEN a_mrg THEN 'reg_missing' END,
                          CASE WHEN a_ren THEN 'renamed_company' END, CASE WHEN a_reloc THEN 'relocated' END, CASE WHEN nn THEN 'namesake_company' END], NULL)
FROM fin2
ORDER BY q_shuffle;

\if :scale
  -- skew of the generated names (what makes super-blocks): top 20 family names, full names and company names without legal form,
  -- the share of rows in the top 10 families, the share of company names that are one common word + legal form (approximate parsing)
  DROP TABLE IF EXISTS lk_scale_stats;
  CREATE TABLE lk_scale_stats (kind text NOT NULL, key text NOT NULL, n bigint NOT NULL, share float8 NOT NULL);
  INSERT INTO lk_scale_stats
  WITH p AS (
      SELECT CASE WHEN locale = 'hu' THEN split_part(regexp_replace(name, '^(Dr\.? |özv\. |ifj\. |id\. )', ''), ' ', 1)
                  ELSE regexp_replace(regexp_replace(name, ' (Jr|Sr)$', ''), '^.* ', '') END AS fam,
             lower(name) AS full_name
      FROM lk_person WHERE name IS NOT NULL
  ), np AS (SELECT count(*)::float8 AS t FROM p),
  fam AS (SELECT fam, count(*) AS n FROM p GROUP BY 1 ORDER BY 2 DESC, 1 LIMIT 20),
  pair AS (SELECT full_name, count(*) AS n FROM p GROUP BY 1 ORDER BY 2 DESC, 1 LIMIT 20),
  c AS (SELECT regexp_replace(name, ' (Kft\.|Bt\.|Zrt\.|Nyrt\.|Ltd|LLC|Inc)$', '') AS base FROM lk_company WHERE name IS NOT NULL),
  nc AS (SELECT count(*)::float8 AS t FROM c),
  comp AS (SELECT base, count(*) AS n FROM c GROUP BY 1 ORDER BY 2 DESC, 1 LIMIT 20)
  SELECT 'family_top', fam, n, n / np.t FROM fam, np
  UNION ALL SELECT 'person_name_top', full_name, n, n / np.t FROM pair, np
  UNION ALL SELECT 'company_base_top', base, n, n / nc.t FROM comp, nc
  UNION ALL SELECT 'family_top10_share', 'top 10 families', sum(n)::bigint, sum(n) / (SELECT t FROM np) FROM (SELECT n FROM fam ORDER BY n DESC LIMIT 10) x
  UNION ALL SELECT 'company_one_word_share', 'one word + legal form', count(*), count(*) / (SELECT t FROM nc) FROM c WHERE position(' ' IN base) = 0;
  ALTER TABLE lk_person SET (autovacuum_enabled = true);
  ALTER TABLE lk_company SET (autovacuum_enabled = true);
\endif
ANALYZE lk_person;
ANALYZE lk_company;
