<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Ranking\RankingProfile;
use Fuzzphony\Core\Ranking\Thresholds;

/**
 * Fluent, validating builder:
 *
 *   IndexDefinition::builder('products')
 *       ->fromTable('product')
 *       ->field('name', 'A', fuzzy: true)
 *       ->field('description', 'C')
 *       ->filter('price', 'int')
 *       ->build();
 */
final class IndexBuilder
{
    private ?Source $source = null;
    /** @var list<FieldDefinition> */
    private array $fields = [];
    /** @var list<FilterDefinition> */
    private array $filters = [];
    /** @var list<Watch> */
    private array $watches = [];
    /** @var IdType|array<string, IdType> one type for every id part, or part => type */
    private IdType|array $idType = IdType::Int;
    /** @var list<string> the parts of a composite id of the single source (empty: one id column) */
    private array $idParts = [];
    private SyncMode $sync = SyncMode::Queue;
    private TriggerLevel $triggerLevel = TriggerLevel::Statement;
    private TextConfig $text;
    private ?string $boost = null;
    private ?string $recency = null;
    private ?string $tenant = null;
    private Synonyms $synonyms;
    private bool $log = true;
    /** @var array<string, RankingProfile> */
    private array $profiles = [];
    private Thresholds $thresholds;
    /** @var class-string|null */
    private ?string $entityClass = null;
    /** @var list<IndexSource> */
    private array $sources = [];
    /** @var list<string> */
    private array $sourceProblems = [];
    /** @var list<string> */
    /** @var array<string, string> name => column */
    private array $returnable = [];

    /** @var list<string> */
    private array $returnableClashes = [];

    public function __construct(private readonly string $name)
    {
        $this->text = new TextConfig();
        $this->thresholds = new Thresholds();
        $this->synonyms = new Synonyms();
    }

    /** @param string|list<string> $idColumn the id column, or the columns of a composite id in key order (`['order_id', 'line_no']`) */
    public function fromTable(string $table, string|array $idColumn = 'id'): self
    {
        [$column, $this->idParts] = $this->idColumns($idColumn, '');
        $this->source = Source::table($table, $column);

        return $this;
    }

    /**
     * Any SELECT returning one row per document (joins welcome). Remember to watch() joined tables.
     *
     * The SQL is trusted developer input and is embedded verbatim in generated DDL (functions and
     * triggers): never build it from user input. It must not contain the "$fuzzphony$" dollar-quote tag.
     *
     * @param string|list<string> $idColumn the id column, or the columns of a composite id in key order (an expression id is a column alias)
     */
    public function fromQuery(string $sql, string|array $idColumn = 'id'): self
    {
        [$column, $this->idParts] = $this->idColumns($idColumn, '');
        $this->source = Source::query($sql, $column);

        return $this;
    }

    /**
     * The source query from an SQL file, read now (so its content is part of the definition and its fingerprint). The path is relative
     * to $baseDir (default: the current working directory; the bundle uses the project root) and must stay inside it.
     *
     * @param string|list<string> $idColumn see fromQuery()
     */
    public function fromQueryFile(string $path, ?string $baseDir = null, string|array $idColumn = 'id'): self
    {
        return $this->fromQuery(QueryFile::read($this->name, $path, $baseDir), $idColumn);
    }

    /**
     * A source of a multi-source index: a SELECT returning `id` and every field and filter column of the index (alias your own
     * columns to the common names). The name is the `kind` of its hits. The SQL is trusted developer input (see fromQuery()).
     *
     * @param array<array-key, mixed>      $watch  Watch objects, or table => "SELECT ... :id" / table => { ids, key, columns } as in YAML
     * @param class-string|null            $entity
     * @param array<array-key, string>        $returnable columns of this source (a list, or alias => column) a search may return with SearchBuilder::with()
     * @param IdType|string|array<string, IdType|string>|null $idType one type for every id part, or part => type
     * @param string|list<string>             $idColumn the id column, or the columns of a composite id (its key is `<name>:10|2`)
     */
    public function source(string $name, string $sql, ?string $entity = null, array $watch = [], IdType|string|array|null $idType = null, string|array $idColumn = 'id', array $returnable = []): self
    {
        [$column, $parts] = $this->idColumns($idColumn, sprintf(' of source "%s"', $name));

        return $this->addSource($name, Source::query($sql, $column), $entity, $watch, $idType, $returnable, $parts);
    }

    /**
     * A source of a multi-source index read straight from a table (its columns must carry the index's field and filter names, or
     * the `column:` of each); the table is watched automatically.
     *
     * @param array<array-key, mixed> $watch
     * @param class-string|null       $entity
     * @param array<array-key, string>   $returnable columns of this source (a list, or alias => column) a search may return with SearchBuilder::with()
     * @param IdType|string|array<string, IdType|string>|null $idType see source()
     * @param string|list<string>        $idColumn see source()
     */
    public function sourceFromTable(string $name, string $table, ?string $entity = null, array $watch = [], IdType|string|array|null $idType = null, string|array $idColumn = 'id', array $returnable = []): self
    {
        [$column, $parts] = $this->idColumns($idColumn, sprintf(' of source "%s"', $name));

        return $this->addSource($name, Source::table($table, $column), $entity, $watch, $idType, $returnable, $parts);
    }

    /**
     * @param array<array-key, mixed> $watch
     * @param class-string|null       $entity
     * @param array<array-key, string> $returnable
     * @param IdType|string|array<array-key, mixed>|null $idType
     * @param list<string>            $parts the parts of a composite id (empty: one id column)
     */
    private function addSource(string $name, Source $source, ?string $entity, array $watch, IdType|string|array|null $idType, array $returnable = [], array $parts = []): self
    {
        $types = $this->parseIdType($idType ?? IdType::Int, sprintf(' of source "%s"', $name));
        $key = $this->keyOf($source, $parts, $types, sprintf('Source "%s": ', $name));
        $source = $key === null ? $source : $source->withKey($key);
        $type = $key === null ? self::singleType($source, $types) : IdType::String;
        ['map' => $map, 'clashes' => $clashes] = Returnable::normalise($returnable);
        foreach ($clashes as $clash) {
            $this->sourceProblems[] = sprintf('Source "%s": %s', $name, $clash);
        }
        ['plain' => $plain, 'aliases' => $aliases] = Returnable::split($map);
        $this->sources[] = new IndexSource($name, $source, $this->watchList($name, $watch), $entity, $type, $plain, $aliases);

        return $this;
    }

    /**
     * @param array<array-key, mixed> $watch
     *
     * @return list<Watch>
     */
    private function watchList(string $source, array $watch): array
    {
        $list = [];
        foreach ($watch as $key => $entry) {
            if ($entry instanceof Watch) {
                $list[] = $entry;
            } elseif (is_string($key) && is_string($entry)) {
                $list[] = new Watch($key, $entry);
            } elseif (is_string($key) && is_array($entry)) {
                $columns = $entry['columns'] ?? null;
                if ($columns !== null && (!is_array($columns) || array_filter($columns, 'is_string') !== $columns)) {
                    $this->sourceProblems[] = sprintf('Source "%s": watch on "%s": "columns" must be a list of strings.', $source, $key);
                    $columns = null;
                }
                $ids = is_string($entry['ids'] ?? null) ? $entry['ids'] : 'SELECT :id';
                $columns = $columns === null || $columns === [] ? null : array_values($columns);
                $watchKey = $entry['key'] ?? 'id';
                if (is_array($watchKey) && $watchKey !== [] && array_is_list($watchKey) && array_filter($watchKey, 'is_string') === $watchKey) {
                    $list[] = self::keyedWatch($key, $ids, $watchKey, $columns);
                } else {
                    if (!is_string($watchKey)) {
                        $this->sourceProblems[] = sprintf('Source "%s": watch on "%s": "key" must be a column name or a non-empty list of column names.', $source, $key);
                    }
                    $list[] = new Watch($key, $ids, is_string($watchKey) ? $watchKey : 'id', $columns);
                }
            } else {
                $this->sourceProblems[] = sprintf('Source "%s": a watch is a Watch object or table => "SELECT ... :id" / table => { ids, key, columns }.', $source);
            }
        }

        return $list;
    }

    /** @param ManyValues|array<array-key, mixed>|null $many the values come from a child table: ManyValues, or ['from' => ..., 'key' => ..., 'column' => ..., 'limit' => 50] */
    public function field(string $name, Weight|string $weight = Weight::B, bool $fuzzy = false, bool $highlight = true, ?string $column = null, ?string $granted = null, bool $code = false, ManyValues|array|null $many = null, Analyzer|string $analyzer = Analyzer::None, bool $contains = false): self
    {
        $weight = $weight instanceof Weight ? $weight : EnumOption::parse(Weight::class, strtoupper($weight), $this->name, 'weight', sprintf(' of field "%s"', $name));
        $this->fields[] = new FieldDefinition($name, $weight, $fuzzy, $highlight, $column, $granted, $code, is_array($many) ? ManyValues::fromArray($this->name, sprintf('Field "%s"', $name), $many) : $many, Analyzer::parse($analyzer, $this->name, $name), $contains);

        return $this;
    }

    /** @param ManyValues|array<array-key, mixed>|null $many see field() */
    public function filter(string $name, FilterType|string $type, ?string $column = null, ManyValues|array|null $many = null): self
    {
        $type = $type instanceof FilterType ? $type : EnumOption::parse(FilterType::class, $type, $this->name, 'filter type', sprintf(' of filter "%s"', $name));
        $this->filters[] = new FilterDefinition($name, $type, $column, is_array($many) ? ManyValues::fromArray($this->name, sprintf('Filter "%s"', $name), $many) : $many);

        return $this;
    }

    /**
     * Re-index the documents affected by a change in $table. $affectedIds is a SELECT returning the
     * affected document ids, with ":id" standing for the changed row's $keyColumn value.
     *
     * The SQL is trusted developer input and is embedded verbatim in generated trigger functions:
     * never build it from user input. It must not contain the "$fuzzphony$" dollar-quote tag.
     *
     * A composite key of the changed row (`$keyColumn` a list: `['order_id', 'line_no']`) binds each key column as `:<column>`
     * (`SELECT :order_id, :line_no`); the SELECT returns the document id (every part of a composite id, in key order).
     *
     * @param string|list<string> $keyColumn
     * @param list<string>|null   $columns
     */
    public function watch(string $table, string $affectedIds = 'SELECT :id', string|array $keyColumn = 'id', ?array $columns = null): self
    {
        // Normalize [] to null at the source, so Watch::$columns is never a distinguishable-
        // but-equivalent [] — every downstream consumer already treats them the same anyway.
        if (is_array($keyColumn)) {
            $this->watches[] = self::keyedWatch($table, $affectedIds, $this->columnList($keyColumn, sprintf('The key of the watch on "%s"', $table)), $columns !== [] ? $columns : null);
        } else {
            $this->watches[] = new Watch($table, $affectedIds, $keyColumn, $columns !== [] ? $columns : null);
        }

        return $this;
    }

    /**
     * The type of the id: one type, or for a composite id one type for every part (`'int'`) or one per part
     * (`['order_id' => 'int', 'code' => 'string']`, every part named). Types: int, uuid, string.
     *
     * @param IdType|string|array<string, IdType|string> $type
     */
    public function idType(IdType|string|array $type): self
    {
        $this->idType = $this->parseIdType($type, '');

        return $this;
    }

    /**
     * @param IdType|string|array<array-key, mixed> $type
     *
     * @return IdType|array<string, IdType>
     */
    private function parseIdType(IdType|string|array $type, string $context): IdType|array
    {
        if (!is_array($type)) {
            return $type instanceof IdType ? $type : EnumOption::parse(IdType::class, $type, $this->name, 'id type', $context);
        }
        if ($type === [] || array_is_list($type)) {
            throw new InvalidDefinition($this->name, [sprintf('The id type%s must be one type (int, uuid, string) or a map of id part => type, e.g. { order_id: int, line_no: int }.', $context)]);
        }
        $types = [];
        foreach ($type as $part => $one) {
            $part = (string) $part;
            $types[$part] = $one instanceof IdType ? $one : EnumOption::parse(IdType::class, is_string($one) ? $one : get_debug_type($one), $this->name, 'id type', sprintf(' of id part "%s"%s', $part, $context));
        }

        return $types;
    }

    /**
     * @param string|array<array-key, mixed> $idColumn
     *
     * @return array{string, list<string>} the id column (the first part of a composite id) and the parts of a composite id (empty: one column)
     */
    private function idColumns(string|array $idColumn, string $context): array
    {
        if (is_string($idColumn)) {
            return [$idColumn, []];
        }
        $columns = $this->columnList($idColumn, 'The id' . $context);

        return [$columns[0], count($columns) > 1 ? $columns : []];
    }

    /**
     * @param array<array-key, mixed> $columns
     *
     * @return non-empty-list<string>
     */
    private function columnList(array $columns, string $what): array
    {
        $strings = array_values(array_filter($columns, 'is_string'));
        if ($strings === [] || !array_is_list($columns) || count($strings) !== count($columns)) {
            throw new InvalidDefinition($this->name, [sprintf('%s must be a column name or a non-empty list of column names, e.g. [order_id, line_no].', $what)]);
        }

        return $strings;
    }

    /**
     * A watch keyed by one column (a list of one) or by several (a composite key of the changed row).
     *
     * @param non-empty-list<string> $keyColumns
     * @param list<string>|null      $columns
     */
    private static function keyedWatch(string $table, string $affectedIds, array $keyColumns, ?array $columns): Watch
    {
        return count($keyColumns) === 1
            ? new Watch($table, $affectedIds, $keyColumns[0], $columns)
            : new Watch($table, $affectedIds, $keyColumns[0], $columns, keyColumns: $keyColumns);
    }

    /**
     * The composite key of a source with several id parts; null for one id column. A map of types must name exactly the parts.
     *
     * @param list<string>                 $parts
     * @param IdType|array<string, IdType> $type
     */
    private function keyOf(Source $source, array $parts, IdType|array $type, string $label): ?CompositeKey
    {
        $columns = $parts === [] ? [$source->idColumn] : $parts;
        $problems = [];
        foreach (array_keys(array_filter(array_count_values($columns), static fn(int $n): bool => $n > 1)) as $twice) {
            // CompositeKey is keyed by part name: a part listed twice would silently become one
            $problems[] = sprintf('%sId part "%s" is listed twice.', $label, $twice);
        }
        if (is_array($type)) {
            foreach (array_diff(array_keys($type), $columns) as $unknown) {
                $problems[] = sprintf('%sThe id type names "%s", which is not a part of the id (%s).', $label, $unknown, implode(', ', $columns));
            }
            foreach (array_diff($columns, array_keys($type)) as $missing) {
                $problems[] = sprintf('%sThe id type gives no type for the id part "%s": name every part or give one type for all.', $label, $missing);
            }
        }
        if ($problems !== []) {
            throw new InvalidDefinition($this->name, $problems);
        }

        return $parts === [] ? null : CompositeKey::of($parts, $type);
    }

    /** @param IdType|array<string, IdType> $type the type of a single id column (a map names only that column: keyOf() checked it) */
    private static function singleType(Source $source, IdType|array $type): IdType
    {
        return is_array($type) ? ($type[$source->idColumn] ?? IdType::Int) : $type;
    }

    public function sync(SyncMode|string $mode): self
    {
        $this->sync = $mode instanceof SyncMode ? $mode : EnumOption::parse(SyncMode::class, $mode, $this->name, 'sync mode');

        return $this;
    }

    public function triggerLevel(TriggerLevel|string $level): self
    {
        $this->triggerLevel = $level instanceof TriggerLevel ? $level : EnumOption::parse(TriggerLevel::class, $level, $this->name, 'trigger level');

        return $this;
    }

    public function language(string $language, bool $unaccent = true): self
    {
        $this->text = new TextConfig($language, $unaccent);

        return $this;
    }

    public function boostBy(string $column): self
    {
        $this->boost = $column;

        return $this;
    }

    public function recencyBy(string $column): self
    {
        $this->recency = $column;

        return $this;
    }

    /** Marks an already-declared filter() as the tenant scope: every search must supply forTenant(). */
    public function tenant(string $filterName): self
    {
        $this->tenant = $filterName;

        return $this;
    }

    /**
     * Query-side synonyms: groups (`['tv', 'television']`) and one-way rules (`'laptop => notebook'`).
     *
     * @param array<array-key, mixed> $entries
     */
    public function synonyms(array $entries): self
    {
        $this->synonyms = Synonyms::fromEntries($entries, $this->name);

        return $this;
    }

    /** Query-side synonyms from a file in the Solr format (`tv, television` / `laptop => notebook`), read now. */
    public function synonymsFile(string $path): self
    {
        $this->synonyms = Synonyms::fromFile($path, $this->name);

        return $this;
    }

    /** Whether searches on this index go to the search log (the default); log(false) keeps one out of it. */
    public function log(bool $log = true): self
    {
        $this->log = $log;

        return $this;
    }

    public function profile(string $name, RankingProfile $profile): self
    {
        $this->profiles[$name] = $profile;

        return $this;
    }

    public function thresholds(Thresholds $thresholds): self
    {
        $this->thresholds = $thresholds;

        return $this;
    }

    /** @param class-string $class */
    public function entity(string $class): self
    {
        $this->entityClass = $class;

        return $this;
    }

    /**
     * The columns of the source a search may return with SearchBuilder::with() (Hit::$data): an allow-list of names the source query
     * returns, so an application can render a result row without loading entities. On a multi-source index give it per source instead
     * (source(..., returnable: [...])). A name that is also a `granted` field is only returned to an actor who holds it. An entry may
     * be an alias: `->returnable(['url' => 'slug', 'title'])` returns the column `slug` as `url` (a many field's name returns its values).
     *
     * @param string|array<array-key, string> ...$columns
     */
    public function returnable(string|array ...$columns): self
    {
        foreach ($columns as $entry) {
            ['map' => $this->returnable, 'clashes' => $clashes] = Returnable::normalise(is_array($entry) ? $entry : [$entry], $this->returnable);
            array_push($this->returnableClashes, ...$clashes);
        }

        return $this;
    }

    public function build(): IndexDefinition
    {
        if ($this->sources !== []) {
            return $this->buildMultiSource();
        }
        if ($this->returnableClashes !== []) {
            throw new InvalidDefinition($this->name, $this->returnableClashes);
        }
        ['plain' => $plain, 'aliases' => $aliases] = Returnable::split($this->returnable);
        $source = $this->source ?? Source::table($this->name);
        $key = $this->keyOf($source, $this->idParts, $this->idType, '');
        $definition = new IndexDefinition(
            name: $this->name,
            source: $key === null ? $source : $source->withKey($key),
            fields: $this->fields,
            filters: $this->filters,
            watches: $this->watches,
            // a composite id is stored as its text key
            idType: $key === null ? self::singleType($source, $this->idType) : IdType::String,
            sync: $this->sync,
            text: $this->text,
            boostColumn: $this->boost,
            recencyColumn: $this->recency,
            profiles: $this->profiles + ['default' => new RankingProfile()],
            thresholds: $this->thresholds,
            entityClass: $this->entityClass,
            triggerLevel: $this->triggerLevel,
            tenant: $this->tenant,
            synonyms: $this->synonyms,
            log: $this->log,
            returnable: $plain,
            returnableAs: $aliases,
        );
        DefinitionValidator::assertValid($definition);

        return $definition;
    }

    private function buildMultiSource(): IndexDefinition
    {
        $problems = $this->sourceProblems;
        if ($this->source !== null) {
            $problems[] = 'An index has either one source (fromTable / fromQuery) or several (source / sourceFromTable), not both.';
        }
        if ($this->watches !== []) {
            $problems[] = 'An index with sources declares its watches inside each source (source(..., watch: [...])), not on the index.';
        }
        if ($this->entityClass !== null) {
            $problems[] = 'An index with sources declares the entity class inside each source (source(..., entity: Product::class)), not on the index.';
        }
        if ($this->idType !== IdType::Int) {
            $problems[] = 'An index with sources declares the id type inside each source (source(..., idType: ...)), not on the index.';
        }
        if ($this->returnable !== []) {
            $problems[] = 'An index with sources declares the returnable columns inside each source (source(..., returnable: ["title"])), not on the index.';
        }
        if ($problems !== []) {
            throw new InvalidDefinition($this->name, $problems);
        }
        $definition = new IndexDefinition(
            name: $this->name,
            source: $this->sources[0]->source,
            fields: $this->fields,
            filters: $this->filters,
            idType: IdType::String,
            sync: $this->sync,
            text: $this->text,
            boostColumn: $this->boost,
            recencyColumn: $this->recency,
            profiles: $this->profiles + ['default' => new RankingProfile()],
            thresholds: $this->thresholds,
            triggerLevel: $this->triggerLevel,
            tenant: $this->tenant,
            synonyms: $this->synonyms,
            log: $this->log,
            sources: $this->sources,
        );
        DefinitionValidator::assertValid($definition);

        return $definition;
    }
}
