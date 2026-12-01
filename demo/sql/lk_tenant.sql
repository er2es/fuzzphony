-- The tenant sample of the Linkage dropdown (/linkage/security): a tenant-scoped linkage index over a slice of the synthetic people
-- (tools/linkage/generate.sql). company_id is the tenant (1 Acme, 2 Globex); the two companies share no entity, so a duplicate pair is always
-- inside one tenant. Run once by docker/init.sh when lk_person exists; with DEMO_LINKAGE=0 the table is created empty.
-- public.: schema-qualified, the application role resolves it from its own search_path too.
CREATE TABLE public.lk_tenant_person AS
SELECT id, 1 + (entity_id % 10) AS company_id, name, birth_date, birth_place, mother_name,
       regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id, entity_id
FROM public.lk_person
WHERE entity_id % 10 IN (0, 1);
ALTER TABLE public.lk_tenant_person ADD PRIMARY KEY (id);
