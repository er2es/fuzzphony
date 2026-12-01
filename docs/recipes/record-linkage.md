# Recipe: find the duplicates in an ERP customer table

An ERP has the same customer twice: "Alfa Kft." and "Alfa Kereskedelmi Kft.", one with a tax number and one without, one
typed with a typo. This recipe finds them: it looks a customer up before you create it, groups the whole table into
clusters of the same company, and gives the uncertain pairs to a person to decide. Back to the
[documentation](../README.md).

> **Record linkage is optional and experimental.** Plain search needs none of this, and nothing of it is built or
> registered unless you configure `linkage:`. Its types, the `fuzzphony.linkage.*` configuration and the
> `fuzzphony:linkage:*` commands may change in a minor release. The [guide](../linkage.md) has the full picture.

The tables are the ones of the demo's ERP data set ([demo/sql/erp.sql](../../demo/sql/erp.sql)): `erp_customer`
(name, tax number, email, kind) and `erp_address` (billing and shipping addresses). We work on the customers of
kind `company`.

## 1. Define the index

Linkage reads the sidecar index of an ordinary search index, so you first define one. The query puts everything that
identifies a company in one row: the name, the tax number cleaned to digits, the email and the billing city.

<!-- tested: tests/Recipes/RecordLinkage/config/indexes.yaml -->
```yaml
fuzzphony:
  indexes:
    erp_dupes:
      source:
        query: >-
          SELECT cu.id, cu.name, lower(cu.email) AS email,
                 regexp_replace(coalesce(cu.tax_no, ''), '[^0-9]', '', 'g') AS tax_no,
                 coalesce((SELECT ad.city FROM erp_address ad
                           WHERE ad.customer_id = cu.id AND ad.kind = 'billing' ORDER BY ad.id LIMIT 1), '') AS city
          FROM erp_customer cu WHERE cu.kind = 'company'
      fields:
        name: { weight: A, fuzzy: true }
        city: { weight: C, fuzzy: true }
      filters:
        tax_no: string
        email: string
      language: simple
      sync: manual          # a snapshot you refresh on purpose; use queue mode if the table changes all day
```

Then `bin/console fuzzphony:schema --apply` and `bin/console fuzzphony:reindex erp_dupes`.

## 2. Get a profile from the wizard

The wizard drafts the profile. It is opt-in: `--linkage` answers yes to "Set up record linkage for this index?"
(without it the wizard asks, and the default is no).

```bash
bin/console fuzzphony:wizard erp_customer --name=erp_dupes --linkage
```

It proposes a comparator for each field it recognises, one blocking pass, and prints a profile checked by the real
validator. It is a starting point, so review it. For this table the reviewed result is:

<!-- tested: tests/Recipes/RecordLinkage/config/linkage.yaml -->
```yaml
fuzzphony:
  linkage:
    profiles:
      erp_company:
        index: erp_dupes
        locales: [hu, en]
        compare:
          name: company_name
          tax_no: { comparator: identifier, scheme: hu.tax_number }
          email: exact
          city: place
        block: [tax_no, email, name]       # how candidates are found: same tax number, same email, similar name
        dedupe: true                       # allows the batch run and the review queue
        rules:                             # bounded, explained adjustments after the sum
          tax_agrees: { all: { tax_no: exact_valid }, floor: match }
          tax_conflict: { any: { tax_no: disagree }, none: { tax_no: agree }, cap: review }
```

The two rules say: a matching valid tax number is a match, and two different tax numbers are never more than a
review. The demo's company profile in
[demo/config/packages/fuzzphony.yaml](../../demo/config/packages/fuzzphony.yaml) uses the same rule keys.

## 3. Train

```bash
bin/console fuzzphony:linkage:train erp_company
```

No labels are needed: the weights are learned from the table itself and activated. A profile that is not trained
refuses lookups. In production the worker retrains by itself when the table has drifted
([keeping it fresh](../linkage-freshness.md)); `fuzzphony:linkage:train erp_company --if-stale` does the same from cron.

## 4. Look a customer up

Before a clerk creates "Alfa Kereskedelmi Kft.", ask whether it exists:

```bash
bin/console fuzzphony:linkage:match erp_company -s name='Alfa Kereskedelmi Kft.' -s tax_no=12345676-2-06 -s city=Szeged
```

From PHP (`$linker` is the `Fuzzphony\RecordLinkage\Linker` service, `$actor` the signed-in user):

<!-- tested: tests/Recipes/RecordLinkage/RecordLinkageTest.php#lookup -->
```php
$result = $linker->profile('erp_company')->asActor($actor)->limit(5)->match([
    'name' => 'Alfa Kereskedelmi Kft.',
    'tax_no' => '12345676-2-06',
    'city' => 'Szeged',
]);

foreach ($result->candidates as $candidate) {
    // verdict: match, review or non-match; similarity in percent; the evidence per field
    printf("%s %s %.0f%%\n", $candidate->id, $candidate->verdict->value, $candidate->similarity);
}
```

A lookup goes through the same gate as a search: authorization (`FUZZPHONY_LINK`), tenant isolation, guards and a
rate-limit token. Add `->unlogged()` if the lookup must not reach the search log.

## 5. A worked example: what a result looks like

`fuzzphony:linkage:match` prints a header and, for each candidate, a table with the evidence of every compared
field. This is a real output of the demo's `person` profile for a typo in the given name (the numbers come from the demo's
synthetic data and its trained weights, so yours will differ; the debug metric lines and the second candidate are left out):

```
php bin/console fuzzphony:linkage:match person -s name="Kovacs Janso" -s birth_date=1976-06-19 -s birth_place=Polgardi --limit 1

1 candidate(s) of 19 scored, 2 at match or review, weights v1, 19.5 ms

#1 lk_people 610  88 % (3/3 fields)  P=1.0000  match  W=24.86 bits  (passes: birth_date+name, name)

  field         level                bits     m        u           similarity   note
  name          family_given_close   +8.43    0.1544   0.0004477   0.98
  mother_name   missing              +0.00    1        1
  birth_date    exact                +13.34   0.897    8.675e-5
  birth_place   exact                +5.93    0.7494   0.01229     1.00
  tax_id        missing              +0.00    1        1
```

- `bits` is the weight of that field's evidence. A positive number argues for "same company", a negative one against.
  `W` is the sum and `P` the probability it turns into. A field the probe does not have counts as 0.
- A rule that fired is a line `rule:<name>` with its change in bits (levels `bonus`, `penalty`, `floor`, `cap`).
- `verdict` follows two thresholds of the probability (`--match` and `--review` change them for one run). With
  `--json` you get the same data as `candidates[].fields[]`.

The measured numbers (precision and recall per kind of corruption) are in the
[linkage tools README](https://github.com/er2es/fuzzphony/blob/main/tools/linkage/README.md). They come from synthetic
data, so measure your own (step 8).

## 6. Dedupe the whole table

```bash
bin/console fuzzphony:linkage:dedupe erp_company --dry-run    # every phase but the swap: look at the numbers first
bin/console fuzzphony:linkage:dedupe erp_company
```

The run scores the candidate pairs of the whole index and groups the rows into clusters of one company. It is a batch
snapshot. An unfinished run continues with `--resume` and is thrown away with `--restart`. From PHP,
`$linker->profile('erp_company')->asActor($actor)->clusterOf($id)` returns the cluster of one customer.

## 7. Review and decide

Pairs that are neither clearly the same nor clearly different go to a queue, most uncertain first:

```bash
bin/console fuzzphony:linkage:review erp_company
bin/console fuzzphony:linkage:decide erp_company 1042 877 same --note='same VAT, moved office'
bin/console fuzzphony:linkage:decide erp_company 1042 990 different --note='branch, own tax number'
```

A decision is stored with salted fingerprints of the rows and in a hash-chained audit log (`fuzzphony:linkage:audit`
checks it). The next dedupe run applies it: the pair is in one cluster, or never. `--undo` removes a decision. If a row
changed after you decided, the `on_change` setting of the profile's `dedupe` says whether the decision is kept or
suspended (the doctor warns about changed pairs). Keep personal data out of notes.

## 8. Measure it on your own pairs

Label a few hundred pairs by hand, some the same and some different, from your own table:

```
key_a,key_b,label
1042,877,same
1042,990,different
```

```bash
bin/console fuzzphony:linkage:evaluate erp_company pairs.csv --errors=5
```

You get precision, recall and F1, a threshold sweep, and with `--what-if=match:0.97,review:0.7` what would happen if you
moved the thresholds. `--errors=5` lists the worst false positives and negatives with their per-field levels, which is
where you find a missing rule. Do this before you trust the verdicts.

## 9. Privacy and production

- **Personal data.** A company contact can be a person. Erasure (`fuzzphony:linkage:forget`), subject access
  (`fuzzphony:linkage:subject`), retention (`fuzzphony:linkage:purge`) and backup restores (`fuzzphony:linkage:erased`)
  are in [linkage privacy](../linkage-privacy.md).
- **Roles and grants.** Who may look up, review, decide and erase is in [roles](../roles.md).
- **Freshness and rollback.** `fuzzphony:worker` retrains the weights when they are out of date.
  `fuzzphony:linkage:weights erp_company` lists the stored versions and can activate an older one.
- **Doctor.** `bin/console fuzzphony:doctor` checks the linkage tables, the training, the dedupe run and the decisions,
  and names the command that fixes each warning.
- **Limits.** [Known limitations](../limitations.md#record-linkage-experimental).
