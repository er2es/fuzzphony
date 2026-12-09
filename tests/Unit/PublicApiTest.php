<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The public API is an explicit list (docs/architecture.md#public-api); every other class,
 * interface and enum in src/ is @internal. From 1.0 the BC promise covers exactly this list.
 */
final class PublicApiTest extends TestCase
{
    private const array PUBLIC = [
        \Fuzzphony\Bridge\Doctrine\DbalConnection::class,
        \Fuzzphony\Bridge\Doctrine\EntityLoader::class,
        \Fuzzphony\Bundle\ApiPlatform\FuzzphonySearchFilter::class,
        \Fuzzphony\Bundle\FuzzphonyBundle::class,
        \Fuzzphony\Core\Analytics\IpMode::class,
        \Fuzzphony\Core\Analytics\ForgetOptions::class,
        \Fuzzphony\Core\Analytics\LogOptions::class,
        \Fuzzphony\Core\Analytics\LoggedSearch::class,
        \Fuzzphony\Core\Analytics\QueryRedactor::class,
        \Fuzzphony\Core\Analytics\QueryStat::class,
        \Fuzzphony\Core\Analytics\RecordStatus::class,
        \Fuzzphony\Core\Analytics\SearchAnalytics::class,
        \Fuzzphony\Core\Analytics\SearchLog::class,
        \Fuzzphony\Core\Analytics\SearchRecord::class,
        \Fuzzphony\Core\Attribute\AsIndexDefinition::class,
        \Fuzzphony\Core\Attribute\SearchField::class,
        \Fuzzphony\Core\Attribute\SearchFilter::class,
        \Fuzzphony\Core\Attribute\Searchable::class,
        \Fuzzphony\Core\Database\Connection::class,
        \Fuzzphony\Core\Database\PdoConnection::class,
        \Fuzzphony\Core\Definition\DefinitionProvider::class,
        \Fuzzphony\Core\Definition\FieldDefinition::class,
        \Fuzzphony\Core\Definition\FilterDefinition::class,
        \Fuzzphony\Core\Definition\FilterType::class,
        \Fuzzphony\Core\Definition\IdType::class,
        \Fuzzphony\Core\Definition\IndexBuilder::class,
        \Fuzzphony\Core\Definition\IndexDefinition::class,
        \Fuzzphony\Core\Definition\IndexSource::class,
        \Fuzzphony\Core\Definition\ManyRank::class,
        \Fuzzphony\Core\Definition\ManyValues::class,
        \Fuzzphony\Core\Definition\Source::class,
        \Fuzzphony\Core\Definition\SyncMode::class,
        \Fuzzphony\Core\Definition\Synonyms::class,
        \Fuzzphony\Core\Definition\TextConfig::class,
        \Fuzzphony\Core\Definition\TriggerLevel::class,
        \Fuzzphony\Core\Definition\Watch::class,
        \Fuzzphony\Core\Definition\Analyzer::class,
        \Fuzzphony\Core\Definition\Weight::class,
        \Fuzzphony\Core\Exception\AccessDenied::class,
        \Fuzzphony\Core\Exception\ActorRequired::class,
        \Fuzzphony\Core\Exception\EngineFailure::class,
        \Fuzzphony\Core\Exception\FuzzphonyException::class,
        \Fuzzphony\Core\Exception\InvalidArgument::class,
        \Fuzzphony\Core\Exception\InvalidConfiguration::class,
        \Fuzzphony\Core\Exception\InvalidDefinition::class,
        \Fuzzphony\Core\Exception\InvalidQuery::class,
        \Fuzzphony\Core\Exception\RateLimited::class,
        \Fuzzphony\Core\Exception\RebuildAlreadyRunning::class,
        \Fuzzphony\Core\Exception\SchemaNotApplied::class,
        \Fuzzphony\Core\Exception\SearchRefused::class,
        \Fuzzphony\Core\Exception\UnknownIndex::class,
        \Fuzzphony\Core\Fuzzphony::class,
        \Fuzzphony\Core\Inspection\Check::class,
        \Fuzzphony\Core\Inspection\CheckStatus::class,
        \Fuzzphony\Core\Inspection\InspectOptions::class,
        \Fuzzphony\Core\Inspection\InspectionReport::class,
        \Fuzzphony\Core\Observability\MetricsCollector::class,
        \Fuzzphony\Core\Query\ManyMatch::class,
        \Fuzzphony\Core\Ranking\FuzzyMode::class,
        \Fuzzphony\Core\Ranking\LimitThresholds::class,
        \Fuzzphony\Core\Ranking\RankingProfile::class,
        \Fuzzphony\Core\Ranking\RelevanceThresholds::class,
        \Fuzzphony\Core\Ranking\RescueThresholds::class,
        \Fuzzphony\Core\Ranking\Thresholds::class,
        \Fuzzphony\Core\Ranking\TypoThresholds::class,
        \Fuzzphony\Core\Schema\SchemaPlan::class,
        \Fuzzphony\Core\Schema\Statement::class,
        \Fuzzphony\Core\Search\Access::class,
        \Fuzzphony\Core\Search\Actor::class,
        \Fuzzphony\Core\Search\ActorResolver::class,
        \Fuzzphony\Core\Search\Explanation::class,
        \Fuzzphony\Core\Search\FacetValue::class,
        \Fuzzphony\Core\Search\FederatedResult::class,
        \Fuzzphony\Core\Search\FederatedSearch::class,
        \Fuzzphony\Core\Search\Hit::class,
        \Fuzzphony\Core\Search\MatchedWord::class,
        \Fuzzphony\Core\Search\ScoreBreakdown::class,
        \Fuzzphony\Core\Search\SearchBuilder::class,
        \Fuzzphony\Core\Search\SearchGuard::class,
        \Fuzzphony\Core\Search\FieldRestrictingGuard::class,
        \Fuzzphony\Core\Search\SearchResult::class,
        \Fuzzphony\Core\Sync\ReindexOptions::class,
        \Fuzzphony\Core\Sync\ReindexResult::class,
        \Fuzzphony\Core\Wizard\Decision::class,
        \Fuzzphony\Core\Wizard\Suggestion::class,
        \Fuzzphony\Core\Wizard\Wizard::class,
        \Fuzzphony\RecordLinkage\Attribute\AsLinkProfile::class,
        \Fuzzphony\RecordLinkage\Active\Advice::class,
        \Fuzzphony\RecordLinkage\Active\NextLabel::class,
        \Fuzzphony\RecordLinkage\Candidate::class,
        \Fuzzphony\RecordLinkage\Definition\Comparator::class,
        \Fuzzphony\RecordLinkage\Definition\LinkProfile::class,
        \Fuzzphony\RecordLinkage\Definition\ProfileDefinition::class,
        \Fuzzphony\RecordLinkage\Definition\Rule::class,
        \Fuzzphony\RecordLinkage\Exception\LinkageNotTrained::class,
        \Fuzzphony\RecordLinkage\LinkExplanation::class,
        \Fuzzphony\RecordLinkage\LinkQuery::class,
        \Fuzzphony\RecordLinkage\LinkResult::class,
        \Fuzzphony\RecordLinkage\Linker::class,
        \Fuzzphony\RecordLinkage\LinkWeights::class,
        \Fuzzphony\RecordLinkage\Golden\CsvCell::class,
        \Fuzzphony\RecordLinkage\Golden\GoldenField::class,
        \Fuzzphony\RecordLinkage\Golden\GoldenRecord::class,
        \Fuzzphony\RecordLinkage\Privacy\ErasureReport::class,
        \Fuzzphony\RecordLinkage\Privacy\ErasureOptions::class,
        \Fuzzphony\RecordLinkage\Privacy\SubjectReport::class,
        \Fuzzphony\RecordLinkage\Review\BulkCriteria::class,
        \Fuzzphony\RecordLinkage\Review\BulkOutcome::class,
        \Fuzzphony\RecordLinkage\Review\BulkOptions::class,
        \Fuzzphony\RecordLinkage\Review\ClusterInfo::class,
        \Fuzzphony\RecordLinkage\Review\ReviewDecision::class,
        \Fuzzphony\RecordLinkage\Review\DecisionOutcome::class,
        \Fuzzphony\RecordLinkage\Review\MembershipStep::class,
        \Fuzzphony\RecordLinkage\Review\MembershipTrail::class,
        \Fuzzphony\RecordLinkage\Review\ReviewPage::class,
        \Fuzzphony\RecordLinkage\Review\ReviewPair::class,
        \Fuzzphony\RecordLinkage\Scoring\FieldComparison::class,
        \Fuzzphony\RecordLinkage\Scoring\MatchThresholds::class,
        \Fuzzphony\RecordLinkage\Scoring\Verdict::class,
        \Fuzzphony\RecordLinkage\Security\LinkAuthorizer::class,
        \Fuzzphony\RecordLinkage\Weights\WeightsProvider::class,
    ];

    /** Source directory => namespace, as in composer.json's autoload. */
    private const array PREFIXES = [
        'Core/' => 'Fuzzphony\\Core\\',
        'Engine/Postgres/' => 'Fuzzphony\\Engine\\Postgres\\',
        'Bridge/Doctrine/' => 'Fuzzphony\\Bridge\\Doctrine\\',
        'Bundle/' => 'Fuzzphony\\Bundle\\',
        'RecordLinkage/' => 'Fuzzphony\\RecordLinkage\\',
    ];

    public function testEveryClassIsEitherPublicApiOrInternal(): void
    {
        $wrong = [];
        foreach (self::classes() as $class) {
            self::assertTrue(class_exists($class) || trait_exists($class) || interface_exists($class) || enum_exists($class), $class . ' does not autoload');
            $internal = str_contains((string) (new \ReflectionClass($class))->getDocComment(), '@internal');
            $public = in_array($class, self::PUBLIC, true);
            if ($internal === $public) {
                $wrong[] = sprintf('%s: %s', $class, $public ? 'public API, but tagged @internal' : 'neither public API nor @internal');
            }
        }

        self::assertSame([], $wrong);
        self::assertCount(121, self::PUBLIC);
        self::assertCount(445, self::classes());
    }

    public function testEveryExceptionTheLinkQueryDocumentsIsPublicApi(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/RecordLinkage/LinkQuery.php');
        preg_match_all('/@throws\s+([A-Za-z|\\\\]+)/', $source, $found);
        $short = array_map(static fn(string $class): string => (new \ReflectionClass($class))->getShortName(), self::PUBLIC);
        $names = array_unique(array_merge(...array_map(static fn(string $list): array => explode('|', $list), $found[1])));

        self::assertNotEmpty($names);
        self::assertSame([], array_values(array_diff($names, $short)), 'documented exceptions that are not public API');
    }

    public function testThePublicApiExposesNoInternalType(): void
    {
        $leaks = [];
        foreach (self::PUBLIC as $class) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (!str_starts_with($method->getDeclaringClass()->getName(), 'Fuzzphony\\') || self::isInternal($method)) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    $leaks = [...$leaks, ...self::internalTypes($parameter->getType(), sprintf('%s::%s() $%s', $class, $method->getName(), $parameter->getName()))];
                }
                $leaks = [...$leaks, ...self::internalTypes($method->getReturnType(), sprintf('%s::%s() return', $class, $method->getName()))];
            }
            foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if (str_starts_with($property->getDeclaringClass()->getName(), 'Fuzzphony\\') && !self::isInternal($property)) {
                    $leaks = [...$leaks, ...self::internalTypes($property->getType(), sprintf('%s::$%s', $class, $property->getName()))];
                }
            }
        }

        self::assertSame([], $leaks);
    }

    public function testTheLeakCheckSeesInternalTypes(): void
    {
        $method = new \ReflectionMethod(\Fuzzphony\Core\Fuzzphony::class, 'engine');

        self::assertSame(['engine: Fuzzphony\Core\Engine\Engine'], self::internalTypes($method->getReturnType(), 'engine'), 'Engine is @internal');
        self::assertSame(
            ['x: Fuzzphony\Core\Support\Coerce'],
            self::internalTypes((new \ReflectionFunction(static fn(\Fuzzphony\Core\Support\Coerce|int|null $c): null => null))->getParameters()[0]->getType(), 'x'),
        );
    }

    /** @return list<string> */
    private static function internalTypes(?\ReflectionType $type, string $where): array
    {
        $named = match (true) {
            $type instanceof \ReflectionNamedType => [$type],
            $type instanceof \ReflectionUnionType, $type instanceof \ReflectionIntersectionType => $type->getTypes(),
            default => [],
        };
        $leaks = [];
        foreach ($named as $single) {
            if (!$single instanceof \ReflectionNamedType || $single->isBuiltin()) {
                continue;
            }
            /** @var class-string $name a non-builtin named type */
            $name = $single->getName();
            if (str_starts_with($name, 'Fuzzphony\\') && self::isInternal(new \ReflectionClass($name))) {
                $leaks[] = sprintf('%s: %s', $where, $name);
            }
        }

        return $leaks;
    }

    /** @param \ReflectionClass<object>|\ReflectionMethod|\ReflectionProperty $reflection */
    private static function isInternal(\ReflectionClass|\ReflectionMethod|\ReflectionProperty $reflection): bool
    {
        return str_contains((string) $reflection->getDocComment(), '@internal');
    }

    public function testTheArchitectureDocListsExactlyThePublicApi(): void
    {
        $docs = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/architecture.md');
        $start = strpos($docs, "\n## Public API\n");
        self::assertNotFalse($start, 'docs/architecture.md has a "## Public API" section');
        $end = strpos($docs, "\n## ", $start + 1);
        $section = $end === false ? substr($docs, $start) : substr($docs, $start, $end - $start);

        foreach (self::PUBLIC as $class) {
            self::assertStringContainsString('`' . $class . '`', $section, $class . ' is missing from the Public API section');
        }
        self::assertSame(count(self::PUBLIC), substr_count($section, '`Fuzzphony\\'), 'the section lists nothing else');
    }

    public function testTheDemoAndTheBenchmarkUseOnlyThePublicApi(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [$root . '/benchmarks/run.php'];
        foreach (['/demo/src/*/*.php', '/demo/src/*/*/*.php'] as $pattern) {
            $found = glob($root . $pattern);
            array_push($files, ...($found !== false ? $found : []));
        }
        $used = [];
        foreach ($files as $file) {
            preg_match_all('/^use (Fuzzphony\\\\[A-Za-z\\\\]+);/m', (string) file_get_contents($file), $matches);
            array_push($used, ...$matches[1]);
        }

        self::assertNotSame([], $used);
        self::assertSame([], array_values(array_diff(array_unique($used), self::PUBLIC)), 'internal classes used by the demo or the benchmark');
    }

    /** @return list<string> */
    private static function classes(): array
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $classes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php' || str_contains($file->getPathname(), 'Resources')) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)), -4);
            foreach (self::PREFIXES as $directory => $namespace) {
                if (str_starts_with($relative, $directory)) {
                    $classes[] = $namespace . str_replace('/', '\\', substr($relative, strlen($directory)));
                }
            }
        }
        sort($classes);

        return $classes;
    }
}
