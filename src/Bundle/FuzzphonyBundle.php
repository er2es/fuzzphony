<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle;

use Composer\InstalledVersions;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntitySearchEvent;
use EasyCorp\Bundle\EasyAdminBundle\Provider\AdminContextProvider;
use Fuzzphony\Bridge\Doctrine\DbalConnection;
use Fuzzphony\Bridge\Doctrine\DoctrineIndexDiscovery;
use Fuzzphony\Bridge\Doctrine\EntityLoader;
use Fuzzphony\Bridge\Doctrine\OrmSyncListener;
use Fuzzphony\Bridge\Doctrine\SchemaAssetFilter;
use Fuzzphony\Bundle\Analytics\BufferedSearchLog;
use Fuzzphony\Bundle\ApiPlatform\FuzzphonySearchFilter;
use Fuzzphony\Bundle\Command\AnalyticsCommand;
use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Command\EasyAdminCommand;
use Fuzzphony\Bundle\Command\LinkageAdviseCommand;
use Fuzzphony\Bundle\Command\LinkageAuditCommand;
use Fuzzphony\Bundle\Command\LinkageDecideCommand;
use Fuzzphony\Bundle\Command\LinkageDecideWhereCommand;
use Fuzzphony\Bundle\Command\LinkageDedupeCommand;
use Fuzzphony\Bundle\Command\LinkageErasedCommand;
use Fuzzphony\Bundle\Command\LinkageEvaluateCommand;
use Fuzzphony\Bundle\Command\LinkageForgetCommand;
use Fuzzphony\Bundle\Command\LinkageGoldenCommand;
use Fuzzphony\Bundle\Command\LinkageGoldenExportCommand;
use Fuzzphony\Bundle\Command\LinkageIncrementalCommand;
use Fuzzphony\Bundle\Command\LinkageMatchCommand;
use Fuzzphony\Bundle\Command\LinkageNextLabelsCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCheckCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCompareCommand;
use Fuzzphony\Bundle\Command\LinkagePurgeCommand;
use Fuzzphony\Bundle\Command\LinkageRefitCommand;
use Fuzzphony\Bundle\Command\LinkageReviewCommand;
use Fuzzphony\Bundle\Command\LinkageSubjectCommand;
use Fuzzphony\Bundle\Command\LinkageTrainCommand;
use Fuzzphony\Bundle\Command\LinkageWeightsCommand;
use Fuzzphony\Bundle\Command\LinkageWhyCommand;
use Fuzzphony\Bundle\Command\ReindexCommand;
use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Bundle\Command\SearchCommand;
use Fuzzphony\Bundle\Command\SearchLogForgetCommand;
use Fuzzphony\Bundle\Command\SearchLogPurgeCommand;
use Fuzzphony\Bundle\Command\VocabularyPruneCommand;
use Fuzzphony\Bundle\Command\WizardCommand;
use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexSetup;
use Fuzzphony\Bundle\EasyAdmin\AdminPaginator;
use Fuzzphony\Bundle\EasyAdmin\AdminSearchListener;
use Fuzzphony\Bundle\EasyAdmin\SetupAfterMigration;
use Fuzzphony\Bundle\EasyAdmin\SetupAfterSearch;
use Fuzzphony\Bundle\EventListener\SearchExceptionListener;
use Fuzzphony\Bundle\EventListener\SearchLogFlushListener;
use Fuzzphony\Bundle\Messenger\MessengerRefreshDispatcher;
use Fuzzphony\Bundle\Messenger\RefreshDocumentsHandler;
use Fuzzphony\Bundle\Observability\MetricsCollectorFactory;
use Fuzzphony\Bundle\Registry\RegistryCacheWarmer;
use Fuzzphony\Bundle\Registry\RegistryFactory;
use Fuzzphony\Bundle\Security\AuthorizationGuard;
use Fuzzphony\Bundle\Security\LinkAuthorization;
use Fuzzphony\Bundle\Security\NullActorResolver;
use Fuzzphony\Bundle\Security\PropertyPathActorResolver;
use Fuzzphony\Bundle\Security\RateLimitGuard;
use Fuzzphony\Bundle\Security\RequestIpActorResolver;
use Fuzzphony\Bundle\Twig\SearchComponent;
use Fuzzphony\Core\Analytics\IpMode;
use Fuzzphony\Core\Analytics\NullSearchLog;
use Fuzzphony\Core\Analytics\PatternQueryRedactor;
use Fuzzphony\Core\Attribute\AsIndexDefinition;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\DefinitionProvider;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Search\ActorResolver;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ImmediateRefreshDispatcher;
use Fuzzphony\Core\Sync\RefreshDispatcher;
use Fuzzphony\Core\Wizard\SourceIntrospector;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\Inspection\DatabaseLocaleCheck;
use Fuzzphony\Engine\Postgres\Inspection\PrivilegeCheck;
use Fuzzphony\Engine\Postgres\Inspection\ServerBuildCheck;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Wizard\PostgresIntrospector;
use Fuzzphony\RecordLinkage\Attribute\AsLinkProfile;
use Fuzzphony\RecordLinkage\Dedupe\DedupeProfiles;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistryFactory;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Maintenance\LinkageIncrementalJob;
use Fuzzphony\RecordLinkage\Maintenance\PurgeJob;
use Fuzzphony\RecordLinkage\Maintenance\RetrainJob;
use Fuzzphony\RecordLinkage\Maintenance\RetrainSchedule;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Privacy\Retention;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use Fuzzphony\RecordLinkage\Weights\PostgresWeights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Symfony\Component\Asset\Context\RequestStackContext;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

/**
 * config/packages/fuzzphony.yaml — everything is optional:
 *
 *   fuzzphony:
 *     connection: default          # DBAL connection name
 *     connections:                 # optional: separate database users (docs/roles.md); each defaults to `connection`
 *       worker: ~                  # fuzzphony:worker and the async refresh: reads the source tables, writes the index tables; no DDL
 *       admin: ~                   # fuzzphony:schema, :reindex, :doctor and the search log commands: DDL, owns the objects
 *     extension_schema: public     # where pg_trgm / unaccent live
 *     schema: public               # where Fuzzphony's own tables and functions live (e.g. fuzzphony)
 *     discover_entities: true      # pick up #[Searchable] entities automatically
 *     worker: { batch_size: 500, idle_sleep: 1.0 }  # one batch = one transaction and one refresh: short locks, steady throughput;
 *                                  # an empty queue costs one query per idle_sleep (1 s); raise batch_size for bulk imports
 *     orm_sync: { async: false, chunk_size: 500 }  # false: no Messenger needed, the refresh runs inside the request's flush;
 *                                  # true: refresh through Messenger (route RefreshDocuments to a transport); chunk_size: ids per RefreshDocuments message
 *     actor:                       # who searches: the tenant scopes tenant-scoped indexes
 *       resolver: app.my_resolver  # a service implementing Fuzzphony\Core\Search\ActorResolver, or:
 *       tenant: account.id         # property path on the Security user (needs symfony/security-bundle + property-access)
 *       user: userIdentifier       # property path on the Security user
 *     search_log:                  # opt-in: record every search for fuzzphony:analytics
 *       enabled: false             # run fuzzphony:schema --apply after enabling
 *       retention_days: 90         # fuzzphony:search-log:purge deletes older rows
 *       redact: [email]            # "email" or regular expressions: matches are stored as [redacted]
 *       ip: off                    # off | masked | full: keep the client IP of the searcher (personal data; masked is recommended)
 *     rate_limit:                  # opt-in: limit how often a tenant or user may search
 *       limiter: search            # a framework.rate_limiter entry (service limiter.search); needs symfony/rate-limiter
 *       per: tenant                # tenant, user or ip (ip without a limiter: 600 searches a minute per client IP, a limiter of the bundle)
 *     authorization:               # opt-in: who may search which index and which fields
 *       enabled: false             # asks isGranted(index_attribute, indexName) and isGranted(field role, indexName)
 *       index_attribute: FUZZPHONY_SEARCH  # write a voter for it, or name an existing attribute such as ROLE_USER
 *       allow_system: true         # false refuses SearchBuilder::asSystem() (a search that skips the guards)
 *     easyadmin: true              # opt-in: the search box of the EasyAdmin lists (docs/easyadmin.md), or in full:
 *       language: simple           # the language of the texts, for word forms (hungarian, english, ...)
 *       exclude: []                # entities that keep EasyAdmin's own search
 *       setup: auto                # when the index of a new controller is made: after a migration, and in dev after its first search (or: migrations, manual)
 *     indexes:
 *       products:              # overrides for an attribute index, or a pure YAML index
 *         thresholds: { relevance: { min_score: 0.05 } }
 *         profiles: { popular: { boost: 0.05, recency: 0.3 } }
 */
final class FuzzphonyBundle extends AbstractBundle
{
    protected string $extensionAlias = 'fuzzphony';

    /** The message when record linkage is configured without a pepper (1.1.8: the kernel secret is no longer the silent default). */
    public const string PEPPER_REQUIRED = 'fuzzphony.linkage.pepper is required when record linkage is configured: set it to an application secret kept outside the database, e.g. pepper: "%env(FUZZPHONY_LINKAGE_PEPPER)%". '
        . 'An install that ran with the old default must carry the value over so its erasure digests stay valid: pepper: "%kernel.secret%" (the current APP_SECRET, and keep it unchanged). See docs/linkage-privacy.md#the-pepper and UPGRADE.md (1.1.8).';

    /** The tag of the services with #[AsIndexDefinition]. */
    public const string INDEX_DEFINITION_TAG = 'fuzzphony.index_definition';

    /** The tag of the services that implement DefinitionProvider (autoconfigured). */
    public const string DEFINITION_PROVIDER_TAG = 'fuzzphony.definition_provider';

    /** The tag of the services with #[AsLinkProfile] (only used when `linkage` is configured). */
    public const string LINK_PROFILE_TAG = 'fuzzphony.link_profile';

    private const string DOCTRINE_PARAMETER = 'fuzzphony.doctrine_orm';

    /** The DBAL connection names DoctrineBundle is configured with (set by prependExtension(), for the check of fuzzphony.connections). */
    private const string DBAL_CONNECTIONS_PARAMETER = 'fuzzphony.dbal_connections';

    /** The framework.rate_limiter entry the bundle prepends for `per: ip` without a `limiter` (service limiter.fuzzphony_ip). */
    private const string DEFAULT_IP_LIMITER = 'fuzzphony_ip';

    /** AbstractBundle assumes the class lives one level below the package root; here it IS the root. */
    #[\Override]
    public function getPath(): string
    {
        return __DIR__;
    }

    /** A service with #[AsIndexDefinition] is tagged for the registry: classes registered as services (autoconfigure) are found without any list. */
    #[\Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->registerAttributeForAutoconfiguration(
            AsIndexDefinition::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(self::INDEX_DEFINITION_TAG);
            },
        );
        $container->registerAttributeForAutoconfiguration(
            AsLinkProfile::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(self::LINK_PROFILE_TAG);
            },
        );
        $container->registerForAutoconfiguration(DefinitionProvider::class)->addTag(self::DEFINITION_PROVIDER_TAG);
    }

    #[\Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('connection')->defaultValue(BundleSettings::DEFAULTS['connection'])->info('Doctrine DBAL connection name')->end()
                ->arrayNode('connections')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('worker')->defaultNull()->info('DBAL connection of fuzzphony:worker and the async refresh (a database user that reads the source tables and writes the index tables, no DDL); default: connection')->end()
                        ->scalarNode('admin')->defaultNull()->info('DBAL connection of fuzzphony:schema, fuzzphony:reindex, fuzzphony:doctor and the search log commands (the user that owns the objects and may run DDL); default: connection')->end()
                    ->end()
                ->end()
                ->scalarNode('extension_schema')->defaultValue(BundleSettings::DEFAULTS['extension_schema'])->info('Schema of the pg_trgm and unaccent extensions')->end()
                ->scalarNode('schema')->defaultValue(BundleSettings::DEFAULTS['schema'])->info('Schema of Fuzzphony\'s own tables, functions and text search configurations (created by fuzzphony:schema --apply)')->end()
                ->booleanNode('discover_entities')->defaultTrue()->info('Register every Doctrine entity with #[Searchable]')->end()
                ->arrayNode('worker')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('batch_size')->defaultValue(BundleSettings::DEFAULTS['worker_batch_size'])->min(1)->end()
                        ->floatNode('idle_sleep')->defaultValue(BundleSettings::DEFAULTS['worker_idle_sleep'])->min(0.05)->end()
                    ->end()
                ->end()
                ->arrayNode('orm_sync')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('async')->defaultFalse()->info('Dispatch Fuzzphony\\Bundle\\Messenger\\RefreshDocuments instead of refreshing inside the request')->end()
                        ->integerNode('chunk_size')->defaultValue(BundleSettings::DEFAULTS['orm_chunk_size'])->min(1)->end()
                    ->end()
                ->end()
                ->arrayNode('actor')
                    ->addDefaultsIfNotSet()
                    ->validate()
                        ->ifTrue(static fn(array $a): bool => $a['resolver'] !== null && ($a['tenant'] !== null || $a['user'] !== null))
                        ->thenInvalid('fuzzphony.actor.resolver cannot be combined with fuzzphony.actor.tenant / fuzzphony.actor.user: the resolver decides both.')
                    ->end()
                    ->children()
                        ->scalarNode('resolver')->defaultNull()->info('Service id of your own Fuzzphony\\Core\\Search\\ActorResolver')->end()
                        ->scalarNode('tenant')->defaultNull()->info('Property path on the Security user that gives the tenant, e.g. account.id')->end()
                        ->scalarNode('user')->defaultNull()->info('Property path on the Security user that gives the user, e.g. userIdentifier')->end()
                    ->end()
                ->end()
                ->arrayNode('search_log')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->info('Record every search (who, what, how many hits) in fuzzphony_search_log; run fuzzphony:schema --apply after enabling')->end()
                        ->integerNode('retention_days')->defaultValue(BundleSettings::DEFAULTS['retention_days'])->min(1)->info('fuzzphony:search-log:purge deletes older rows')->end()
                        ->arrayNode('redact')->scalarPrototype()->end()->info('"email" or a regular expression with delimiters: matches are replaced by [redacted] before anything is stored')->end()
                        ->enumNode('ip')->values(['off', 'masked', 'full'])->defaultValue('off')->info('Keep the client IP (Request::getClientIp(), so framework.trusted_proxies applies) with each search: off, masked (IPv4 /24, IPv6 /48) or full; it is personal data. Run fuzzphony:schema --apply after enabling')->end()
                    ->end()
                ->end()
                ->arrayNode('rate_limit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('limiter')->defaultNull()->info('Name of a framework.rate_limiter entry (service limiter.<name>); empty = no rate limit, except per: ip, which then prepends a default entry (600 a minute, sliding window)')->end()
                        ->enumNode('per')->values(['tenant', 'user', 'ip'])->defaultValue(BundleSettings::DEFAULTS['rate_limit_per'])->info('Whose searches share one bucket: a tenant, a user or a client IP (Request::getClientIp(), so framework.trusted_proxies applies; an IPv6 address by its /64); an actor without that key is not limited')->end()
                    ->end()
                ->end()
                ->arrayNode('authorization')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->info('Check the index and the fields (granted: ...) with Symfony authorization before every search')->end()
                        ->booleanNode('allow_system')->defaultTrue()->info('Honour SearchBuilder::asSystem() (a search that skips the guards and sees every field, logged as "(system)"); false refuses it with AccessDenied')->end()
                        ->scalarNode('index_attribute')->defaultValue(BundleSettings::DEFAULTS['index_attribute'])->info('Checked with isGranted(attribute, indexName) before every search; write a voter for it, or name an existing attribute such as ROLE_USER')->end()
                    ->end()
                ->end()
                ->arrayNode('indexes')
                    ->info('Pure YAML indexes, or overrides (YAML wins) for attribute-defined ones. Validated by Fuzzphony with precise error messages.')
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                ->end()
                ->arrayNode('easyadmin')
                    ->canBeEnabled()
                    ->info('The search box of the EasyAdmin lists: every CRUD controller gets an index of its search fields')
                    ->children()
                        ->scalarNode('language')->defaultValue('simple')->cannotBeEmpty()->info('Text search language of the lists: simple (no word forms), english, hungarian, ...')->end()
                        ->arrayNode('exclude')->scalarPrototype()->end()->info('Entity classes that keep EasyAdmin\'s own search')->end()
                        ->enumNode('setup')->values(['auto', 'migrations', 'manual'])->defaultValue('auto')->info('When the index of a new controller is made: after doctrine:migrations:migrate (migrations), and in the dev environment also after its first search (auto), or only by fuzzphony:easyadmin --apply (manual). Until then EasyAdmin\'s own search answers')->end()
                    ->end()
                ->end()
                ->arrayNode('linkage')
                    ->info('(experimental) Record linkage: absent = nothing is registered or built; `linkage: ~` turns it on without profiles of its own (profile classes with #[AsLinkProfile] are found as services)')
                    ->children()
                        ->arrayNode('locale_paths')->scalarPrototype()->end()->info('Directories with extra or overriding locale packs (<locale>.php)')->end()
                        ->arrayNode('gazetteer_paths')->scalarPrototype()->end()->info('(opt-in) Directories with place gazetteers, one <locale>.places.csv each (id,name,kind,parent,valid_to); default none = places compare exactly as without')->end()
                        ->arrayNode('profiles')
                            ->info('Link profiles by name; validated by Fuzzphony with precise error messages')
                            ->useAttributeAsKey('name')
                            ->variablePrototype()->end()
                        ->end()
                        ->arrayNode('retrain')
                            ->info('The worker (fuzzphony:worker) retrains the weights by itself when the doctor would ask for it (rows without weights, a changed profile, a row count 25 % off); `retrain: false` turns it off, then run fuzzphony:linkage:train <profile> --if-stale yourself')
                            ->canBeDisabled()
                            ->children()
                                ->integerNode('interval')->defaultValue(3600)->min(1)->info('Seconds between two checks')->end()
                                ->integerNode('max_per_day')->defaultValue(1)->min(1)->max(5)->info('Automatic trainings per profile and tenant in 24 hours')->end()
                                ->scalarNode('window')->defaultNull()->info('Only retrain in this daily window, server time, "HH:MM-HH:MM" (e.g. "02:00-05:00"); null = any time')->end()
                            ->end()
                        ->end()
                        ->scalarNode('pepper')->cannotBeEmpty()->info('REQUIRED when linkage is configured: an application secret kept outside the database, mixed into the erasure digests of the block list; NEVER change it once keys are erased (linkage refuses a changed one); e.g. "%env(FUZZPHONY_LINKAGE_PEPPER)%"; to keep the pre-1.1.8 default, set it to "%kernel.secret%" explicitly')->end()
                        ->arrayNode('training')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('frequent_values')
                                    ->info('Frequent names (shared by at least `floor` rows of the tenant) get their own u: the one place linkage stores values; `enabled: false` for a DPIA that allows none (precision on common names drops)')
                                    ->canBeDisabled()
                                    ->children()
                                        ->integerNode('floor')->defaultValue(50)->min(20)->info('Rows that must share a value before it is stored (k-anonymity)')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('retention')
                            ->info('How long linkage keeps its audit log, orphan decisions and review entries; the worker purges once a day (`retention: false` turns the job off: run fuzzphony:linkage:purge yourself). The erasure block list is never purged')
                            ->canBeDisabled()
                            ->children()
                                ->integerNode('audit_days')->defaultValue(730)->min(1)->info('Audit rows older than this are deleted (oldest first: the rest of the chain still verifies)')->end()
                                ->scalarNode('orphan_decisions_days')->defaultValue(30)->validate()->ifTrue(static fn(mixed $v): bool => $v !== null && !(is_int($v) && $v >= 1))->thenInvalid('Must be an integer of at least 1 (days), or null to keep.')->end()->info('A decision whose row is gone for this long is deleted (null = keep)')->end()
                                ->scalarNode('review_days')->defaultValue(180)->validate()->ifTrue(static fn(mixed $v): bool => $v !== null && !(is_int($v) && $v >= 1))->thenInvalid('Must be an integer of at least 1 (days), or null to keep.')->end()->info('Review entries of a run that finished this long ago are deleted (null = keep)')->end()
                                ->scalarNode('decisions_days')->defaultValue(null)->validate()->ifTrue(static fn(mixed $v): bool => $v !== null && !(is_int($v) && $v >= 1))->thenInvalid('Must be an integer of at least 1 (days), or null to keep.')->end()->info('Decisions older than this are deleted (null = keep while both rows exist)')->end()
                                ->scalarNode('clusters_days')->defaultValue(null)->validate()->ifTrue(static fn(mixed $v): bool => $v !== null && !(is_int($v) && $v >= 1))->thenInvalid('Must be an integer of at least 1 (days), or null to keep.')->end()->info('Cluster members of a run that finished this long ago are deleted (null = keep)')->end()
                                ->scalarNode('membership_days')->defaultValue(365)->validate()->ifTrue(static fn(mixed $v): bool => $v !== null && !(is_int($v) && $v >= 1))->thenInvalid('Must be an integer of at least 1 (days), or null to keep.')->end()->info('Incremental membership log steps (why a row joined, left, split or merged) older than this are deleted (null = keep)')->end()
                                ->integerNode('max_rows')->defaultValue(10000)->min(1)->max(1000000)->info('Rows deleted per table, profile and tenant in one purge')->end()
                                ->integerNode('interval')->defaultValue(3600)->min(1)->info('Seconds between two looks until the daily purge has run')->end()
                                ->scalarNode('window')->defaultNull()->info('Only purge in this daily window, server time, "HH:MM-HH:MM"; null = any time')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * With DoctrineBundle, hide Fuzzphony's tables from Doctrine's schema tools (migrations:diff
     * would otherwise propose dropping them). An application that sets its own schema_filter keeps
     * it: merging regexes is its call. Its filter is handed to fuzzphony:doctor, which warns (with
     * the regex to merge) while it still lets Fuzzphony's tables through.
     *
     * The prepend phase sees the raw configuration, so a `connection` or `schema` given as a
     * parameter or an environment variable (`%…%`, `%env(…)%`) cannot be resolved here: then
     * nothing is prepended and the doctor does not check the filter; set the filter yourself.
     */
    #[\Override]
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->prependIpLimiter($builder);
        if (!$builder->hasExtension('doctrine')) {
            return;
        }
        // loadExtension() runs on a temporary builder that has no extensions registered, so it cannot ask hasExtension() itself.
        // It is told that the ORM is configured, not only DoctrineBundle: without `orm:` there is no entity manager service to wire to.
        $builder->setParameter(self::DOCTRINE_PARAMETER, array_any($builder->getExtensionConfig('doctrine'), static fn(mixed $doctrine): bool => is_array($doctrine) && isset($doctrine['orm'])));
        $known = self::dbalConnectionNames($builder->getExtensionConfig('doctrine'));
        if ($known !== []) {
            $builder->setParameter(self::DBAL_CONNECTIONS_PARAMETER, $known);
        }
        $connection = 'default';
        $schema = 'public';
        foreach ($builder->getExtensionConfig('fuzzphony') as $config) {
            if (!is_array($config)) {
                // Defensive: Symfony only hands over arrays of the extension's config.
                continue; // @codeCoverageIgnore
            }
            $connection = is_string($config['connection'] ?? null) ? $config['connection'] : $connection;
            $schema = is_string($config['schema'] ?? null) ? $config['schema'] : $schema;
        }
        if (str_contains($connection, '%') || str_contains($schema, '%')) {
            return;
        }
        $applicationFilter = null;
        foreach ($builder->getExtensionConfig('doctrine') as $doctrine) {
            if (!is_array($doctrine)) {
                // Defensive: Symfony only hands over arrays of the extension's config.
                continue; // @codeCoverageIgnore
            }
            $dbal = is_array($doctrine['dbal'] ?? null) ? $doctrine['dbal'] : [];
            $connections = is_array($dbal['connections'] ?? null) ? $dbal['connections'] : [];
            $named = is_array($connections[$connection] ?? null) ? $connections[$connection] : [];
            $own = $named['schema_filter'] ?? $dbal['schema_filter'] ?? null;
            $applicationFilter = is_string($own) ? $own : $applicationFilter;
        }
        if ($applicationFilter !== null) {
            $builder->setParameter('fuzzphony.app_schema_filter', $applicationFilter);

            return;
        }
        $builder->prependExtensionConfig('doctrine', ['dbal' => ['connections' => [$connection => ['schema_filter' => SchemaAssetFilter::regex($schema)]]]]);
    }

    /**
     * `rate_limit.per: ip` without a `limiter` limits every client IP to 600 searches a minute (a sliding window): a
     * permissive floor that only stops abuse, as a framework.rate_limiter entry of our own. It is prepended, so it is
     * the lowest priority, and it is not prepended at all when the application defines an entry of that name or names a
     * limiter of its own in rate_limit.limiter. The application changes the numbers by defining its own entry and naming it.
     */
    private function prependIpLimiter(ContainerBuilder $builder): void
    {
        $per = null;
        $limiter = null;
        foreach ($builder->getExtensionConfig('fuzzphony') as $config) {
            if (!is_array($config)) {
                // Defensive: Symfony only hands over arrays of the extension's config.
                continue; // @codeCoverageIgnore
            }
            $rateLimit = is_array($config['rate_limit'] ?? null) ? $config['rate_limit'] : [];
            $per = array_key_exists('per', $rateLimit) ? $rateLimit['per'] : $per;
            $limiter = array_key_exists('limiter', $rateLimit) ? $rateLimit['limiter'] : $limiter;
        }
        // without the component (or FrameworkBundle) nothing is prepended: loadExtension() reports the missing package
        if ($per !== 'ip' || ($limiter !== null && $limiter !== '') || !class_exists(RateLimiterFactory::class) || !$builder->hasExtension('framework')) {
            return;
        }
        foreach ($builder->getExtensionConfig('framework') as $framework) {
            if (!is_array($framework)) {
                // Defensive: Symfony only hands over arrays of the extension's config.
                continue; // @codeCoverageIgnore
            }
            $limiters = is_array($framework['rate_limiter'] ?? null) ? $framework['rate_limiter'] : [];
            // the entries are keyed by name directly, and the `limiters` / `limiter` wrappers are accepted too
            foreach ([$limiters, $limiters['limiters'] ?? null, $limiters['limiter'] ?? null] as $named) {
                if (is_array($named) && array_key_exists(self::DEFAULT_IP_LIMITER, $named)) {
                    return;
                }
            }
        }
        $builder->prependExtensionConfig('framework', ['rate_limiter' => [self::DEFAULT_IP_LIMITER => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute']]]);
    }

    /**
     * The connection names DoctrineBundle gets from its raw configuration: the keys of `dbal.connections`, or "default" for the
     * single-connection form. Empty when the configuration does not say (no `dbal`): then nothing can be checked.
     *
     * @param array<array-key, mixed> $configs
     *
     * @return list<string>
     */
    private static function dbalConnectionNames(array $configs): array
    {
        $names = [];
        foreach ($configs as $doctrine) {
            $dbal = is_array($doctrine) && is_array($doctrine['dbal'] ?? null) ? $doctrine['dbal'] : null;
            if ($dbal === null) {
                continue;
            }
            $named = is_array($dbal['connections'] ?? null) ? array_map(strval(...), array_keys($dbal['connections'])) : ['default'];
            $names = [...$names, ...$named, ...(is_string($dbal['default_connection'] ?? null) ? [$dbal['default_connection']] : [])];
        }

        return array_values(array_unique($names));
    }

    /**
     * `fuzzphony.connections.worker` / `.admin` must name a DBAL connection. Only checked when DoctrineBundle's configuration
     * lists its connections (see prependExtension()); a name that is wrong anyway fails the container build with a missing service.
     *
     * @param list<string> $known
     *
     * @internal
     */
    public static function assertKnownConnections(BundleSettings $settings, array $known): void
    {
        if ($known === []) {
            return;
        }
        foreach (['worker' => $settings->workerConnectionName, 'admin' => $settings->adminConnectionName] as $role => $name) {
            if (!in_array($name, $known, true)) {
                throw new InvalidConfiguration(sprintf('fuzzphony.connections.%s names the DBAL connection "%s", which is not configured. Configured connections: %s.', $role, $name, implode(', ', $known)));
            }
        }
    }

    /** @internal */
    public static function assertActorPackages(bool $security, bool $propertyAccess): void
    {
        if (!$security || !$propertyAccess) {
            throw new InvalidConfiguration('fuzzphony.actor.tenant / fuzzphony.actor.user need symfony/security-bundle and symfony/property-access: composer require symfony/security-bundle symfony/property-access');
        }
    }

    /** @internal */
    public static function assertEasyAdminPackage(bool $available): void
    {
        if (!$available) {
            throw new InvalidConfiguration('fuzzphony.easyadmin needs EasyAdmin and Doctrine ORM: composer require easycorp/easyadmin-bundle');
        }
    }

    /** @internal */
    public static function assertRateLimiterPackage(bool $available): void
    {
        if (!$available) {
            throw new InvalidConfiguration('fuzzphony.rate_limit needs symfony/rate-limiter: composer require symfony/rate-limiter');
        }
    }

    /** @internal */
    public static function assertAuthorizationPackage(bool $available): void
    {
        if (!$available) {
            throw new InvalidConfiguration('fuzzphony.authorization needs symfony/security-core (symfony/security-bundle provides the authorization checker): composer require symfony/security-bundle');
        }
    }

    /**
     * A field with `granted` is only hidden from a viewer by the authorization guard: without `fuzzphony.authorization.enabled` every
     * viewer would see it, so the container does not build (an index found by attributes is checked when the registry is built, see RegistryFactory).
     *
     * @param array<array-key, mixed> $indexes the `indexes:` of the configuration
     *
     * @throws InvalidDefinition
     *
     * @internal
     */
    public static function assertGrantedNeedsAuthorization(array $indexes, bool $authorizationEnabled): void
    {
        if ($authorizationEnabled) {
            return;
        }
        foreach ($indexes as $name => $definition) {
            $fields = is_array($definition) && is_array($definition['fields'] ?? null) ? $definition['fields'] : [];
            foreach ($fields as $options) {
                if (is_array($options) && isset($options['granted'])) {
                    throw new InvalidDefinition((string) $name, [RegistryFactory::GRANTED_WITHOUT_AUTHORIZATION]);
                }
            }
        }
    }

    /** @param array<array-key, mixed> $config */
    #[\Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services()->defaults()->autowire(false)->autoconfigure(false);
        // In a real kernel $builder is a temporary builder without extensions: hasExtension() is always false there, so the
        // answer comes from the parameter prependExtension() set on the real one (hasExtension() still serves a direct load()).
        $hasOrm = interface_exists(EntityManagerInterface::class)
            && ($builder->hasExtension('doctrine') || ($builder->hasParameter(self::DOCTRINE_PARAMETER) && $builder->getParameter(self::DOCTRINE_PARAMETER) === true));
        // configure()'s tree guarantees the shapes; AbstractBundle declares $config as a plain array
        $settings = BundleSettings::fromConfig($config, self::DEFAULT_IP_LIMITER);
        self::assertGrantedNeedsAuthorization($settings->indexes, $settings->authorizationEnabled);
        $known = $builder->hasParameter(self::DBAL_CONNECTIONS_PARAMETER) ? $builder->getParameter(self::DBAL_CONNECTIONS_PARAMETER) : [];
        self::assertKnownConnections($settings, is_array($known) ? array_values(array_map(Coerce::str(...), $known)) : []);

        $this->registerConnection($services, $settings);
        $this->registerActorResolver($services, $settings);
        $this->registerGate($services, $settings);
        $services->set('fuzzphony.engine', PostgresEngine::class)
            ->args([service('fuzzphony.connection'), $settings->names->extensionSchema, $settings->names->schema, service('fuzzphony.metrics'), $settings->searchLogEnabled, $settings->retentionDays]);
        $services->alias(Engine::class, 'fuzzphony.engine')->public();
        $this->registerRegistry($services, $builder, $settings, $hasOrm);
        $this->registerSync($services, $settings);
        $this->registerIntegrations($services);
        if ($hasOrm) {
            $listener = $services->set('fuzzphony.orm_sync_listener', OrmSyncListener::class)
                ->args([service('fuzzphony.refresh_dispatcher'), service('fuzzphony.registry')]);
            foreach (['postPersist', 'postUpdate', 'preRemove', 'postFlush'] as $event) {
                $listener->tag('doctrine.event_listener', ['event' => $event, 'connection' => $settings->connectionName]);
            }
        }
        if (is_array($config['easyadmin'] ?? null) && ($config['easyadmin']['enabled'] ?? false) === true) {
            $this->registerEasyAdmin($services, $builder, $settings, $config['easyadmin'], $hasOrm);
        } elseif ($hasOrm && array_key_exists('EasyAdminBundle', $builder->hasParameter('kernel.bundles') ? (array) $builder->getParameter('kernel.bundles') : [])) {
            // switched off in an application with EasyAdmin: the command stays, to remove the indexes and triggers of the time before
            $names = static fn() => inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]);
            $admin = $settings->hasSeparateAdmin() ? '.admin' : '';
            $none = static fn() => inline_service(AdminIndexes::class)->args([service('doctrine'), tagged_locator('fuzzphony.none'), tagged_locator('fuzzphony.none'), $settings->connectionName]);
            $freshness = static fn() => inline_service(IndexFreshness::class)->args([service('fuzzphony.connection' . $admin), $names(), service('fuzzphony.engine' . $admin)]);
            $setup = inline_service(AdminIndexSetup::class)->args([$none(), service('fuzzphony' . $admin), service('fuzzphony.connection' . $admin), $names(), $freshness()]);
            $services->set(EasyAdminCommand::class)->args([$none(), $setup, $freshness(), '', false])->tag('console.command');
        }
        $linkage = array_key_exists('linkage', $config) ? (is_array($config['linkage']) ? $config['linkage'] : []) : null;
        $retrain = is_array($linkage['retrain'] ?? null) && ($linkage['retrain']['enabled'] ?? true) !== false ? $linkage['retrain'] : null;
        $retention = is_array($linkage['retention'] ?? null) ? $linkage['retention'] : [];
        $purge = $linkage !== null && ($retention['enabled'] ?? true) !== false;
        $this->registerConsole($services, $builder, $settings, $linkage !== null, $retrain !== null, $purge);
        if ($linkage !== null) {
            if (!is_string($linkage['pepper'] ?? null) || $linkage['pepper'] === '') {
                throw new InvalidConfigurationException(self::PEPPER_REQUIRED);
            }
            $this->registerLinkage($services, $linkage, $settings, $retrain, $retention, $purge);
        }
    }

    /**
     * Only called when `fuzzphony.linkage` is configured: nothing of record linkage exists in the container otherwise.
     *
     * @param array<array-key, mixed>      $linkage
     * @param array<array-key, mixed>|null $retrain the worker's retraining (null = `retrain: false`)
     * @param array<array-key, mixed>      $retention fuzzphony.linkage.retention
     */
    private function registerLinkage(DefaultsConfigurator $services, array $linkage, BundleSettings $settings, ?array $retrain, array $retention = [], bool $purge = false): void
    {
        $profiles = is_array($linkage['profiles'] ?? null) ? $linkage['profiles'] : [];
        foreach ($profiles as $name => $profile) {
            // the structure of a YAML profile fails the container build; what needs the index (and the database-free registry) fails on first use
            ProfileLoader::fromArray((string) $name, is_array($profile) ? $profile : []);
        }
        $paths = is_array($linkage['locale_paths'] ?? null) ? array_values($linkage['locale_paths']) : [];
        $gazetteers = is_array($linkage['gazetteer_paths'] ?? null) ? array_values($linkage['gazetteer_paths']) : [];
        $services->set('fuzzphony.linkage.profiles', ProfileRegistry::class)
            ->factory([ProfileRegistryFactory::class, 'create'])
            ->args([service('fuzzphony.registry'), $profiles, $paths, tagged_iterator(self::LINK_PROFILE_TAG), $gazetteers]);
        $services->alias(ProfileRegistry::class, 'fuzzphony.linkage.profiles')->public();
        // the trigram GINs of the profiles that opt in (trigram_index): every engine that builds or checks a schema (apply, shadow rebuild, doctor) knows them
        $services->set('fuzzphony.linkage.index_requirements', LinkageIndexes::class)->args([service_closure('fuzzphony.linkage.profiles')]);
        foreach (['fuzzphony.engine' => true, 'fuzzphony.engine.worker' => $settings->hasSeparateWorker(), 'fuzzphony.engine.admin' => $settings->hasSeparateAdmin()] as $engine => $exists) {
            if ($exists) {
                $services->get($engine)->arg(6, service('fuzzphony.linkage.index_requirements'));
            }
        }
        $names = static fn() => inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]); // one inline definition per consumer: a configurator is consumed by its first use
        // the active trained versions, read by the application's (search) role; an application may set its own provider here
        $services->set('fuzzphony.linkage.pepper', Pepper::class)->args([$linkage['pepper']]);
        $services->set('fuzzphony.linkage.weights', PostgresWeights::class)
            ->args([service('fuzzphony.connection'), $names()])
            ->tag('kernel.reset', ['method' => 'resetCaches']);
        $services->alias(WeightsProvider::class, 'fuzzphony.linkage.weights');
        if ($settings->authorizationEnabled) {
            $services->set('fuzzphony.linkage.authorizer', LinkAuthorization::class)
                ->args([service('security.authorization_checker'), service('security.token_storage')]);
        }
        $services->set('fuzzphony.linkage.linker', Linker::class)
            // the dedupe output: read by the application's role, decisions written by the worker's (docs/roles.md)
            ->args([service('fuzzphony'), service('fuzzphony.linkage.profiles'), service('fuzzphony.linkage.weights'), service('fuzzphony.metrics'), $settings->authorizationEnabled ? service('fuzzphony.linkage.authorizer') : null, service('fuzzphony.connection'), service(self::roleService($settings->hasSeparateWorker(), 'fuzzphony.connection.worker', 'fuzzphony.connection')), service('fuzzphony.linkage.pepper')]);
        $services->alias(Linker::class, 'fuzzphony.linkage.linker')->public();
        // fuzzphony:linkage:match is an operator tool like fuzzphony:search: the operator gate runs no guard and asks no voter
        $services->set('fuzzphony.linkage.linker.operator', Linker::class)
            ->args([service('fuzzphony.operator'), service('fuzzphony.linkage.profiles'), service('fuzzphony.linkage.weights'), service('fuzzphony.metrics'), null]);
        $services->set(LinkageMatchCommand::class)->args([service('fuzzphony.linkage.linker.operator')])->tag('console.command');
        $services->set(LinkageEvaluateCommand::class)->args([service('fuzzphony.linkage.linker.operator')])->tag('console.command');
        // training and the versions run as system with the admin connection (DDL-owning role, like fuzzphony:reindex)
        $admin = self::roleService($settings->hasSeparateAdmin(), 'fuzzphony.admin', 'fuzzphony');
        $adminConnection = self::roleService($settings->hasSeparateAdmin(), 'fuzzphony.connection.admin', 'fuzzphony.connection');
        // the review and decide commands: operator tools on the admin connection (it owns the dedupe tables), as system
        $services->set('fuzzphony.linkage.linker.admin', Linker::class)
            ->args([service('fuzzphony.operator'), service('fuzzphony.linkage.profiles'), service('fuzzphony.linkage.weights'), service('fuzzphony.metrics'), null, service($adminConnection), service($adminConnection), service('fuzzphony.linkage.pepper')]);
        $services->set(LinkageReviewCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkageDecideCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkageDecideWhereCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkagePlacesCheckCommand::class)->tag('console.command');
        $services->set(LinkagePlacesCompareCommand::class)->args([service('fuzzphony.linkage.profiles')])->tag('console.command');
        $services->set(LinkageWhyCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkageGoldenCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkageGoldenExportCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set('fuzzphony.linkage.trainer', Trainer::class)->args([service($admin), service($adminConnection), service('fuzzphony.linkage.profiles')]);
        $services->set('fuzzphony.linkage.store', WeightsStore::class)->args([service($adminConnection), $names()]);
        $services->set('fuzzphony.linkage.freshness', Freshness::class)->args([service($admin), service('fuzzphony.linkage.profiles'), service($adminConnection), $names()]);
        $frequent = is_array($linkage['training'] ?? null) && is_array($linkage['training']['frequent_values'] ?? null) ? $linkage['training']['frequent_values'] : [];
        $trainOptions = static fn() => inline_service(TrainOptions::class)->args(['$frequencyFloor' => Coerce::int($frequent['floor'] ?? 50), '$frequentValues' => ($frequent['enabled'] ?? true) !== false]);
        $services->set(LinkageTrainCommand::class)->args([service('fuzzphony.linkage.trainer'), service('fuzzphony.linkage.store'), service('fuzzphony.linkage.profiles'), service('fuzzphony.linkage.freshness'), $trainOptions()])->tag('console.command');
        $services->set(LinkageWeightsCommand::class)->args([service('fuzzphony.linkage.store'), service('fuzzphony.linkage.trainer'), service('fuzzphony.linkage.profiles')])->tag('console.command');
        // active learning and the tuning advisor: read the decisions, store at most an inactive candidate version, change nothing else
        $services->set(LinkageNextLabelsCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        $services->set(LinkageAdviseCommand::class)->args([service('fuzzphony.linkage.linker.admin'), service('fuzzphony.linkage.store'), service('fuzzphony.linkage.trainer'), service('fuzzphony.linkage.profiles')])->tag('console.command');
        $services->set(LinkageRefitCommand::class)->args([service('fuzzphony.linkage.linker.admin'), service('fuzzphony.linkage.store'), service('fuzzphony.linkage.trainer'), service('fuzzphony.linkage.profiles')])->tag('console.command');
        // batch dedupe (profiles with dedupe:), as system with the admin connection; it reads the active weights there too
        $services->set('fuzzphony.linkage.dedupe', DedupeRun::class)
            ->args([service($admin), service($adminConnection), service('fuzzphony.linkage.profiles'), inline_service(PostgresWeights::class)->args([service($adminConnection), $names()]), service('fuzzphony.linkage.pepper')]);
        $services->set(LinkageDedupeCommand::class)->args([service('fuzzphony.linkage.dedupe'), service('fuzzphony.linkage.profiles')])->tag('console.command');
        // incremental linkage (profiles with dedupe.incremental): the command is the manual and replay path, the job (a no-op without such a profile) keeps the clusters current in the worker
        $services->set('fuzzphony.linkage.incremental', IncrementalRun::class)
            ->args([service($admin), service($adminConnection), service('fuzzphony.linkage.profiles'), inline_service(PostgresWeights::class)->args([service($adminConnection), $names()]), service('fuzzphony.linkage.pepper')]);
        $services->set(LinkageIncrementalCommand::class)->args([service('fuzzphony.linkage.incremental'), service('fuzzphony.linkage.profiles')])->tag('console.command');
        $services->set('fuzzphony.linkage.incremental_job', LinkageIncrementalJob::class)
            ->args([service('fuzzphony.linkage.incremental'), service('logger')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'fuzzphony']);
        // data protection (forget, subject access, retention, erasure-log export/import, audit chain), as system with the admin connection
        $days = static fn(string $key, ?int $default): ?int => array_key_exists($key, $retention) ? ($retention[$key] === null ? null : Coerce::int($retention[$key])) : $default;
        $policy = new Retention(Coerce::int($retention['audit_days'] ?? 730), $days('orphan_decisions_days', 30), $days('review_days', 180), $days('decisions_days', null), $days('clusters_days', null), Coerce::int($retention['max_rows'] ?? 10000), $days('membership_days', 365)); // a wrong value fails the container build
        $services->set('fuzzphony.linkage.privacy', LinkagePrivacy::class)
            ->args([service($admin), service($adminConnection), service('fuzzphony.linkage.profiles'), inline_service(Retention::class)->args([$policy->auditDays, $policy->orphanDecisionDays, $policy->reviewDays, $policy->decisionDays, $policy->clusterDays, $policy->maxRows, $policy->membershipDays]), service('fuzzphony.linkage.pepper')]);
        $services->set(LinkageForgetCommand::class)->args([service('fuzzphony.linkage.linker.admin'), service('fuzzphony.linkage.privacy')])->tag('console.command');
        $services->set(LinkageSubjectCommand::class)->args([service('fuzzphony.linkage.linker.admin')])->tag('console.command');
        foreach ([LinkagePurgeCommand::class, LinkageErasedCommand::class, LinkageAuditCommand::class] as $command) {
            $services->set($command)->args([service('fuzzphony.linkage.privacy')])->tag('console.command');
        }
        if ($purge) {
            $window = is_string($retention['window'] ?? null) ? $retention['window'] : null;
            $schedule = new RetrainSchedule(Coerce::int($retention['interval'] ?? 3600), 1, $window, 'fuzzphony.linkage.retention'); // a wrong value fails the container build
            $services->set('fuzzphony.linkage.purge', PurgeJob::class)
                ->args([service('fuzzphony.linkage.privacy'), inline_service(RetrainSchedule::class)->args([$schedule->interval, 1, $window, 'fuzzphony.linkage.retention']), service('logger')->nullOnInvalid()])
                ->tag('monolog.logger', ['channel' => 'fuzzphony']);
        }
        if ($retrain !== null) {
            $window = is_string($retrain['window'] ?? null) ? $retrain['window'] : null;
            $schedule = new RetrainSchedule(Coerce::int($retrain['interval'] ?? 3600), Coerce::int($retrain['max_per_day'] ?? 1), $window); // a wrong value fails the container build
            // the worker's job registry: retraining; the dedupe schedule (linkage.dedupe.schedule, default off, a MaintenanceJob around
            // fuzzphony.linkage.dedupe with an --if-stale condition) is the next entry here: not wired in 1.1.0
            $services->set('fuzzphony.linkage.retrain', RetrainJob::class)
                ->args([
                    service($admin),
                    service('fuzzphony.linkage.trainer'),
                    service('fuzzphony.linkage.store'),
                    service('fuzzphony.linkage.freshness'),
                    service('fuzzphony.linkage.profiles'),
                    inline_service(RetrainSchedule::class)->args([$schedule->interval, $schedule->maxPerDay, $window]),
                    $trainOptions(),
                    service('logger')->nullOnInvalid(),
                ])
                ->tag('monolog.logger', ['channel' => 'fuzzphony']);
        }
    }

    /** The service of a role: its own when fuzzphony.connections gives the role another connection, otherwise the one everything shares. */
    private static function roleService(bool $separate, string $own, string $shared): string
    {
        return $separate ? $own : $shared;
    }

    /** The DBAL connection and the metrics collector. */
    private function registerConnection(DefaultsConfigurator $services, BundleSettings $settings): void
    {
        $services->set('fuzzphony.connection', DbalConnection::class)
            ->args([service(sprintf('doctrine.dbal.%s_connection', $settings->connectionName))]);
        $services->alias(Connection::class, 'fuzzphony.connection');
        // the worker's and the admin's connection, only when fuzzphony.connections names another one (docs/roles.md);
        // otherwise everything keeps using fuzzphony.connection (see roleService())
        foreach (['worker' => $settings->workerConnectionName, 'admin' => $settings->adminConnectionName] as $role => $name) {
            if ($name === $settings->connectionName) {
                continue;
            }
            $services->set('fuzzphony.connection.' . $role, DbalConnection::class)
                ->args([service(sprintf('doctrine.dbal.%s_connection', $name))]);
        }

        // Decided when the service is built (MetricsCollectorFactory::create()), not here at
        // loadExtension() time: CLI and FPM share this compiled container but commonly disagree
        // about apcu (apc.enable_cli=0 by default), so baking the choice into the compiled
        // definition would let whichever process warms the cache first decide it for both.
        $services->set('fuzzphony.metrics', MetricsCollector::class)
            ->factory([MetricsCollectorFactory::class, 'create'])
            ->args([service('logger')])
            // Routable/filterable as its own channel when MonologBundle is installed; a no-op tag
            // otherwise. Without it, LoggingMetricsCollector's lines are stuck in the app's default
            // channel with no way to exclude them.
            ->tag('monolog.logger', ['channel' => 'fuzzphony']);
        $services->alias(MetricsCollector::class, 'fuzzphony.metrics');
    }

    /** Who searches: the configured resolver, wrapped when the client IP is in use, and the query redactor. */
    private function registerActorResolver(DefaultsConfigurator $services, BundleSettings $settings): void
    {
        // with the client IP in use (stored by the log, or the rate-limit key) the configured resolver is wrapped: it adds
        // the address of the request to an actor that has none. What is STORED is decided by the gate (IpMode) alone.
        $wrapsResolver = $settings->ipMode !== IpMode::Off || $settings->per === 'ip';
        $resolverId = $wrapsResolver ? 'fuzzphony.actor_resolver.inner' : 'fuzzphony.actor_resolver';
        if ($settings->actorResolver !== null) {
            $services->alias($resolverId, $settings->actorResolver)->public();
        } elseif ($settings->tenantPath !== null || $settings->userPath !== null) {
            self::assertActorPackages(interface_exists(TokenStorageInterface::class), interface_exists(PropertyAccessorInterface::class));
            $services->set($resolverId, PropertyPathActorResolver::class)
                ->args([service('security.token_storage'), service('property_accessor'), $settings->tenantPath, $settings->userPath])
                ->public();
        } else {
            $services->set($resolverId, NullActorResolver::class)->public();
        }
        if ($wrapsResolver) {
            $services->set('fuzzphony.actor_resolver', RequestIpActorResolver::class)
                ->args([service($resolverId), service('request_stack')])
                ->public();
        }
        $services->alias(ActorResolver::class, 'fuzzphony.actor_resolver')->public();

        if ($settings->redact !== []) {
            $services->set('fuzzphony.query_redactor', PatternQueryRedactor::class)
                ->factory([PatternQueryRedactor::class, 'fromSettings'])
                ->args([$settings->redact]);
        }
    }

    /** The guards (authorization first: a search that is denied must not spend a rate-limit token) and the gates that run them. */
    private function registerGate(DefaultsConfigurator $services, BundleSettings $settings): void
    {
        $guards = [];
        if ($settings->authorizationEnabled) {
            self::assertAuthorizationPackage(interface_exists(AuthorizationCheckerInterface::class));
            $services->set('fuzzphony.guard.authorization', AuthorizationGuard::class)
                ->args([service('security.authorization_checker'), service('security.token_storage'), $settings->indexAttribute]);
            $guards[] = service('fuzzphony.guard.authorization');
        }
        if ($settings->limiterName !== '') {
            self::assertRateLimiterPackage(class_exists(RateLimiterFactory::class));
            $services->set('fuzzphony.guard.rate_limit', RateLimitGuard::class)
                ->args([service('limiter.' . $settings->limiterName), $settings->per, '%kernel.secret%', service('fuzzphony.metrics'), service('logger')]);
            $guards[] = service('fuzzphony.guard.rate_limit');
        }
        $gateArguments = static fn(array $guards, mixed $actors): array => [
            service('fuzzphony.metrics'),
            service('logger'),
            $settings->searchLogEnabled ? service('fuzzphony.search_log') : inline_service(NullSearchLog::class),
            $settings->searchLogEnabled && $settings->redact !== [] ? service('fuzzphony.query_redactor') : null,
            $guards,
            $settings->ipMode,
            $actors,
            $settings->allowSystem,
        ];
        $services->set('fuzzphony.search_gate', SearchGate::class)
            ->args($gateArguments($guards, service('fuzzphony.actor_resolver')))
            ->tag('monolog.logger', ['channel' => 'fuzzphony']); // its log line goes to the same channel as the metrics
        $services->alias(SearchGate::class, 'fuzzphony.search_gate');
        // fuzzphony:search is an operator tool with database access: it runs no guard (a console has no Security
        // token, so authorization would deny it). Its searches are still counted and, with the log on, logged.
        $services->set('fuzzphony.search_gate.operator', SearchGate::class)
            ->args($gateArguments([], null))
            ->tag('monolog.logger', ['channel' => 'fuzzphony']);
        $services->set('fuzzphony.exception_listener', SearchExceptionListener::class)->tag('kernel.event_listener', ['event' => 'kernel.exception', 'priority' => 64]);
    }

    /** The entity discovery, the index registry, the Fuzzphony services and the introspector. */
    private function registerRegistry(DefaultsConfigurator $services, ContainerBuilder $builder, BundleSettings $settings, bool $hasOrm): void
    {
        if ($hasOrm) {
            $services->set('fuzzphony.discovery', DoctrineIndexDiscovery::class)
                ->args([service('doctrine.orm.entity_manager')]);
            $services->set('fuzzphony.entity_loader', EntityLoader::class)
                ->args([service('doctrine.orm.entity_manager'), service('fuzzphony')]);
            $services->alias(EntityLoader::class, 'fuzzphony.entity_loader')->public();
        }

        $cache = $builder->hasParameter('kernel.debug') && $builder->getParameter('kernel.debug') === false ? service('cache.system')->nullOnInvalid() : null;
        $projectDir = $builder->hasParameter('kernel.project_dir') && is_string($builder->getParameter('kernel.project_dir')) ? $builder->getParameter('kernel.project_dir') : null;
        $discovery = $hasOrm && $settings->discoverEntities ? service('fuzzphony.discovery') : null;
        $services->set('fuzzphony.registry', IndexRegistry::class)
            ->factory([RegistryFactory::class, 'create'])
            ->args([
                $settings->indexes,
                $discovery,
                // Prod only: discovery loads the metadata of every entity, so its result is kept in cache.system (cache:clear drops it).
                // Without kernel.debug (or when it is unknown) nothing is cached and an edited attribute shows up on the next request.
                $cache,
                // Web requests only: a command, a worker or a consumer (PHP_SAPI "cli") always discovers fresh. The parameter is a test seam
                // (the real-kernel test proves the cache from the command line), not a configuration option.
                $builder->hasParameter('fuzzphony.registry_cache_in_cli') && $builder->getParameter('fuzzphony.registry_cache_in_cli') === true,
                $projectDir,
                $settings->authorizationEnabled,
                tagged_iterator(self::INDEX_DEFINITION_TAG),
                // Providers are called on every build and never cached; the warmer below does not get them (a build host has no database).
                tagged_iterator(self::DEFINITION_PROVIDER_TAG),
            ]);
        if ($cache !== null) {
            // cache:warmup fills the discovery cache, so an immutable image with a read-only cache directory never writes it per request.
            $services->set('fuzzphony.registry_cache_warmer', RegistryCacheWarmer::class)
                ->args([$settings->indexes, $discovery, $cache, $projectDir, $settings->authorizationEnabled, tagged_iterator(self::INDEX_DEFINITION_TAG)])
                ->tag('kernel.cache_warmer');
        }
        $services->alias(IndexRegistry::class, 'fuzzphony.registry');

        $services->set('fuzzphony', Fuzzphony::class)
            ->args([service('fuzzphony.engine'), service('fuzzphony.registry'), service('fuzzphony.search_gate')]);
        $services->alias(Fuzzphony::class, 'fuzzphony')->public();
        $services->set('fuzzphony.operator', Fuzzphony::class)
            ->args([service('fuzzphony.engine'), service('fuzzphony.registry'), service('fuzzphony.search_gate.operator')]);
        // the same library on the worker's and on the admin's connection, only when fuzzphony.connections names another one
        foreach (['worker' => $settings->hasSeparateWorker(), 'admin' => $settings->hasSeparateAdmin()] as $role => $separate) {
            if (!$separate) {
                continue;
            }
            $services->set('fuzzphony.engine.' . $role, PostgresEngine::class)
                ->args([service('fuzzphony.connection.' . $role), $settings->names->extensionSchema, $settings->names->schema, service('fuzzphony.metrics'), $settings->searchLogEnabled, $settings->retentionDays]);
            $services->set('fuzzphony.' . $role, Fuzzphony::class)
                ->args([service('fuzzphony.engine.' . $role), service('fuzzphony.registry'), service('fuzzphony.search_gate')]);
        }

        $services->set('fuzzphony.introspector', PostgresIntrospector::class)->args([service('fuzzphony.connection'), $settings->names->schema]);
        $services->alias(SourceIntrospector::class, 'fuzzphony.introspector');
    }

    /** How a change of a document reaches the index: in the request, or through Messenger. */
    private function registerSync(DefaultsConfigurator $services, BundleSettings $settings): void
    {
        if ($settings->ormSyncAsync) {
            if (!interface_exists(\Symfony\Component\Messenger\MessageBusInterface::class)) {
                // symfony/messenger is a dev dependency, so the test run can't reach this line.
                throw new InvalidConfiguration('fuzzphony.orm_sync.async requires symfony/messenger: composer require symfony/messenger'); // @codeCoverageIgnore
            }
            $services->set('fuzzphony.refresh_dispatcher', MessengerRefreshDispatcher::class)
                ->args([service('messenger.default_bus'), $settings->ormSyncChunkSize]);
        } else {
            $services->set('fuzzphony.refresh_dispatcher', ImmediateRefreshDispatcher::class)->args([service('fuzzphony.engine')]);
        }
        $services->alias(RefreshDispatcher::class, 'fuzzphony.refresh_dispatcher');
        if (interface_exists(\Symfony\Component\Messenger\MessageBusInterface::class)) {
            $services->set('fuzzphony.messenger.refresh_handler', RefreshDocumentsHandler::class)
                ->args([service(self::roleService($settings->hasSeparateWorker(), 'fuzzphony.worker', 'fuzzphony')), service('fuzzphony.metrics')])
                ->tag('messenger.message_handler');
        }
    }

    /** The API Platform filter and the Live Component, when their packages are installed. */
    private function registerIntegrations(DefaultsConfigurator $services): void
    {
        if (interface_exists(\ApiPlatform\Doctrine\Orm\Filter\FilterInterface::class)) {
            // #[ApiFilter(FuzzphonySearchFilter::class)] creates per-resource copies of this definition
            $services->set(FuzzphonySearchFilter::class)
                ->args([service('fuzzphony'), 'q', 'default', 500, service('fuzzphony.actor_resolver')])
                ->autowire()
                ->tag('api_platform.filter');
        }

        if (class_exists(\Symfony\UX\LiveComponent\Attribute\AsLiveComponent::class)) {
            $services->set(SearchComponent::class)
                ->args([service('fuzzphony'), service('fuzzphony.actor_resolver')])
                ->autoconfigure();
        }
    }

    private static function easyAdminVersion(): string
    {
        return InstalledVersions::isInstalled('easycorp/easyadmin-bundle') ? (string) InstalledVersions::getVersion('easycorp/easyadmin-bundle') : '';
    }

    /**
     * The search box of the EasyAdmin lists (docs/easyadmin.md): only when `fuzzphony.easyadmin` is enabled.
     *
     * @param array<array-key, mixed> $config fuzzphony.easyadmin
     */
    private function registerEasyAdmin(DefaultsConfigurator $services, ContainerBuilder $builder, BundleSettings $settings, array $config, bool $hasOrm): void
    {
        self::assertEasyAdminPackage($hasOrm && interface_exists(CrudControllerInterface::class));
        $exclude = is_array($config['exclude'] ?? null) ? array_values(array_map(static fn(mixed $class): string => ltrim(Coerce::str($class), '\\'), $config['exclude'])) : [];
        foreach ($exclude as $class) {
            if (!class_exists($class)) {
                throw new InvalidConfiguration(sprintf('fuzzphony.easyadmin.exclude names the class "%s", which does not exist.', $class));
            }
        }
        $production = $builder->hasParameter('kernel.debug') && $builder->getParameter('kernel.debug') === false;
        $services->set('fuzzphony.easyadmin.indexes', AdminIndexes::class)
            ->args([
                service('doctrine'),
                tagged_locator('ea.crud_controller'),
                tagged_locator('ea.dashboard_controller'),
                $settings->connectionName,
                Coerce::str($config['language'] ?? 'simple'),
                $exclude,
                service('security.untracked_token_storage')->nullOnInvalid(),
                service('request_stack')->nullOnInvalid(),
                $production ? service('cache.system')->nullOnInvalid() : null,
            ])
            ->tag(self::DEFINITION_PROVIDER_TAG);
        if ($production) {
            $services->get('fuzzphony.easyadmin.indexes')->tag('kernel.cache_warmer');
        }

        $names = static fn() => inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]);
        $admin = $settings->hasSeparateAdmin() ? '.admin' : '';
        $worker = $settings->hasSeparateWorker() ? '.worker' : '';
        $services->set('fuzzphony.easyadmin.freshness', IndexFreshness::class)->args([service('fuzzphony.connection' . $admin), $names(), service('fuzzphony.engine' . $admin)]);
        $services->set('fuzzphony.easyadmin.setup', AdminIndexSetup::class)
            ->args([service('fuzzphony.easyadmin.indexes'), service('fuzzphony' . $admin), service('fuzzphony.connection' . $admin), $names(), service('fuzzphony.easyadmin.freshness')]);
        $setup = $config['setup'] ?? 'auto';
        $developing = $setup === 'auto' && $builder->hasParameter('kernel.environment') && $builder->getParameter('kernel.environment') === 'dev';
        if ($developing) {
            $services->set('fuzzphony.easyadmin.setup_after_search', SetupAfterSearch::class)
                ->args([service('fuzzphony.easyadmin.setup'), service('logger')->nullOnInvalid()])
                ->tag('monolog.logger', ['channel' => 'fuzzphony'])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate']);
        }
        $services->set('fuzzphony.easyadmin.search_listener', AdminSearchListener::class)
            // the operator's searches run no guard: EasyAdmin has checked who may open the list, and says which fields this user may search
            ->args([service('fuzzphony.easyadmin.indexes'), service('fuzzphony.operator'), service('fuzzphony.engine'), inline_service(IndexFreshness::class)->args([service('fuzzphony.connection' . $worker), $names(), service('fuzzphony.engine' . $worker)]), service('logger')->nullOnInvalid(), $developing ? service('fuzzphony.easyadmin.setup_after_search') : null, service('fuzzphony.metrics'), service(AdminContextProvider::class)->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'fuzzphony'])
            ->tag('kernel.event_listener', ['event' => AfterEntitySearchEvent::class, 'priority' => 100]); // before the application's listeners: they add to our condition, as they did to EasyAdmin's
        // a package of its own: the application's default one may be a manifest that knows only its own files
        $services->set('fuzzphony.easyadmin.assets', PathPackage::class)
            ->args(['/bundles/fuzzphony', inline_service(StaticVersionStrategy::class)->args([substr((string) md5_file(__DIR__ . '/public/' . AdminSearchListener::SCRIPT), 0, 8)]), inline_service(RequestStackContext::class)->args([service('request_stack')])])
            ->tag('assets.package', ['package' => AdminSearchListener::ASSETS]);
        $services->set('fuzzphony.easyadmin.paginator', AdminPaginator::class)
            ->decorate(EntityPaginatorInterface::class)
            ->args([service('.inner'), service('fuzzphony.easyadmin.search_listener')]);
        if ($setup !== 'manual') {
            $services->set('fuzzphony.easyadmin.setup_after_migration', SetupAfterMigration::class)
                ->args([service('fuzzphony.easyadmin.setup'), $setup === 'auto' ? 100_000 : null])
                ->tag('kernel.event_listener', ['event' => 'console.terminate']);
        }
        $services->set(EasyAdminCommand::class)->args([service('fuzzphony.easyadmin.indexes'), service('fuzzphony.easyadmin.setup'), service('fuzzphony.easyadmin.freshness'), self::easyAdminVersion()])->tag('console.command');
    }

    /** The console commands, and the search log with its commands when it is enabled. */
    private function registerConsole(DefaultsConfigurator $services, ContainerBuilder $builder, BundleSettings $settings, bool $linkage, bool $retrain = false, bool $purge = false): void
    {
        $applicationSchemaFilter = $builder->hasParameter('fuzzphony.app_schema_filter')
            ? Coerce::str($builder->getParameter('fuzzphony.app_schema_filter'))
            : null;
        $admin = self::roleService($settings->hasSeparateAdmin(), 'fuzzphony.admin', 'fuzzphony');
        $adminConnection = self::roleService($settings->hasSeparateAdmin(), 'fuzzphony.connection.admin', 'fuzzphony.connection');
        $commands = [
            SchemaCommand::class => [service($admin), service($adminConnection), inline_service(Grants::class)->args([inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]), $settings->searchLogEnabled, ...($linkage ? [true, inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles')]), inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles'), true]), inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles'), false, true])] : [])])],
            DoctorCommand::class => [service($admin), $applicationSchemaFilter, $settings->names->schema, $settings->authorizationEnabled, inline_service(PrivilegeCheck::class)->args([
                service($adminConnection),
                inline_service(Grants::class)->args([inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]), $settings->searchLogEnabled, ...($linkage ? [true, inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles')]), inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles'), true]), inline_service(DedupeProfiles::class)->args([service('fuzzphony.linkage.profiles'), false, true])] : [])]),
                // the roles in use: the application's, the worker's, and the admin's only when it is a user of its own (an admin that is the application user is not asked for DDL)
                ['search' => service('fuzzphony.connection'), 'worker' => service(self::roleService($settings->hasSeparateWorker(), 'fuzzphony.connection.worker', 'fuzzphony.connection')), ...($settings->hasSeparateAdmin() ? ['admin' => service('fuzzphony.connection.admin')] : [])],
            ]), null, inline_service(ServerBuildCheck::class)->args([service($adminConnection)]), inline_service(DatabaseLocaleCheck::class)->args([service($adminConnection)])],
            ReindexCommand::class => [service($admin), service('fuzzphony.metrics')],
            VocabularyPruneCommand::class => [service($admin)],
            WorkerCommand::class => [service(self::roleService($settings->hasSeparateWorker(), 'fuzzphony.worker', 'fuzzphony')), $settings->workerBatchSize, $settings->workerIdleSleep, service('fuzzphony.metrics'), ...($linkage ? [array_values(array_filter([$retrain ? service('fuzzphony.linkage.retrain') : null, $purge ? service('fuzzphony.linkage.purge') : null, service('fuzzphony.linkage.incremental_job')]))] : [])],
            SearchCommand::class => [service('fuzzphony.operator')],
            WizardCommand::class => [service('fuzzphony.introspector'), service('fuzzphony.engine'), service('fuzzphony.connection')],
        ];
        if ($linkage) {
            // only with `linkage:` configured: the weights table in the schema and the grants, the linkage checks in the doctor
            $names = static fn() => inline_service(Names::class)->args([$settings->names->extensionSchema, $settings->names->schema]); // one inline definition per consumer: a configurator is consumed by its first use
            $commands[SchemaCommand::class][] = inline_service(SchemaPlan::class)->factory([DedupeSchema::class, 'plan'])->args([$names(), service('fuzzphony.linkage.profiles'), service($admin), service('fuzzphony.linkage.pepper')]);
            $commands[DoctorCommand::class][5] = inline_service(LinkageDoctor::class)->args([service($admin), service('fuzzphony.linkage.profiles'), service($adminConnection), $names(), service('fuzzphony.linkage.privacy')]);
        }
        if ($builder->has('fuzzphony.easyadmin.indexes')) {
            array_push($commands[DoctorCommand::class], self::easyAdminVersion(), service('fuzzphony.easyadmin.freshness'));
        }
        if ($settings->searchLogEnabled) {
            $services->set('fuzzphony.search_log', BufferedSearchLog::class)
                ->args([service_closure('fuzzphony.engine'), service('fuzzphony.metrics'), service('logger')])
                ->tag('monolog.logger', ['channel' => 'fuzzphony'])
                ->tag('kernel.reset', ['method' => 'reset']); // a worker or a long-running server flushes between messages and requests
            $services->set('fuzzphony.search_log_flush_listener', SearchLogFlushListener::class)
                ->args([service('fuzzphony.search_log')])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate'])
                ->tag('kernel.event_listener', ['event' => 'console.terminate']);
            $commands[AnalyticsCommand::class] = [service($admin)];
            $commands[SearchLogPurgeCommand::class] = [service($admin), $settings->retentionDays];
            $commands[SearchLogForgetCommand::class] = [service($admin)];
        }
        foreach ($commands as $class => $args) {
            $services->set($class)->args($args)->tag('console.command');
        }
    }
}
