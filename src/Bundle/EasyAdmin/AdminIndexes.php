<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\DashboardControllerInterface;
use Fuzzphony\Bridge\Doctrine\EntitySource;
use Fuzzphony\Core\Definition\DefinitionProvider;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\Weight;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Identifier;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @internal An index for every entity that has an EasyAdmin CRUD controller, made of what the application has already said: the search
 * fields of its controllers and the Doctrine mapping. A property that is not indexed (a secret, a number, a property of an unusual
 * mapping) is no error: EasyAdmin's own condition answers for it.
 */
final class AdminIndexes implements DefinitionProvider, CacheWarmerInterface
{
    /** Of the index names; the clean-up goes by it. */
    public const string PREFIX = 'easyadmin_';

    private const string CACHE_KEY = 'fuzzphony_easyadmin_indexes';

    /** The Doctrine types EasyAdmin searches as text (EntityRepository::getSearchablePropertiesConfig()). */
    private const array TEXT = ['ascii_string', 'string', 'text', 'citext', 'array', 'simple_array'];

    /** Never copied into an index, whatever the search fields say. Matched against the whole path, `api_token.value`. */
    private const string SECRET = '/password|passwd|passphrase|passcode|secret|credential|token|salt|hash|(?:api|private|access|recovery|backup|security)_?(?:key|code|answer)|(?:^|[_.])(?:pin|cvv|cvc|otp|totp|pwd)(?:[_.]|$)/';

    /** One typing mistake in a code or a number is another code: these are found by their parts, not by likeness. */
    private const string CODE = '/(?:^|_)(?:sku|code|number|ref|reference|phone|mobile|fax|zip|postcode|vat|iban|bic|swift|isbn|ean|gtin|upc|barcode|serial|uuid)(?:_|$)/';

    /** Among the search fields: all text properties of the entity itself, EasyAdmin's default. */
    private const string EVERY = '*';

    /** A GIN index takes this many columns. */
    private const int MAX_FIELDS = 32;

    /** @var array<class-string, AdminIndex>|null */
    private ?array $indexes = null;

    /**
     * @param ServiceProviderInterface<object> $controllers the CRUD controllers
     * @param ServiceProviderInterface<object> $dashboards
     * @param string                           $connection  the DBAL connection Fuzzphony works on
     * @param list<string>                     $exclude     entities that keep EasyAdmin's own search
     * @param CacheItemPoolInterface|null      $cache       null in debug mode
     * @param bool                             $cacheInCli  for tests
     */
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly ServiceProviderInterface $controllers,
        private readonly ServiceProviderInterface $dashboards,
        private readonly string $connection,
        private readonly string $language = 'simple',
        private readonly array $exclude = [],
        private readonly ?TokenStorageInterface $tokens = null,
        private readonly ?RequestStack $requests = null,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly bool $cacheInCli = false,
    ) {}

    #[\Override]
    public function definitions(): iterable
    {
        foreach ($this->all() as $admin) {
            if ($admin->index !== null) {
                yield $admin->index;
            }
        }
    }

    public function of(string $entity): ?AdminIndex
    {
        return $this->all()[$entity] ?? null;
    }

    /** @return array<class-string, AdminIndex> by entity */
    public function all(): array
    {
        if ($this->indexes !== null) {
            return $this->indexes;
        }
        // a command always looks at the application as it is, like the discovery of the attribute indexes
        $item = \PHP_SAPI === 'cli' && !$this->cacheInCli ? null : $this->cache?->getItem(self::CACHE_KEY);
        $cached = $item?->get();
        if (is_array($cached) && array_all($cached, static fn(mixed $one): bool => $one instanceof AdminIndex)) {
            /** @var array<class-string, AdminIndex> $cached */
            return $this->indexes = $cached;
        }
        $this->indexes = $this->build();
        $this->store($this->indexes);

        return $this->indexes;
    }

    #[\Override]
    public function isOptional(): bool
    {
        return true;
    }

    /** @return list<string> */
    #[\Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->store($this->indexes = $this->build());

        return [];
    }

    /** @param array<class-string, AdminIndex> $indexes */
    private function store(array $indexes): void
    {
        try {
            $this->cache?->save($this->cache->getItem(self::CACHE_KEY)->set($indexes));
        } catch (\Throwable) {
            // a cache that cannot be written costs the next request this work
        }
    }

    /** @return array<class-string, AdminIndex> */
    private function build(): array
    {
        $entities = $this->searchFields();
        $names = array_map(self::name(...), array_keys($entities));
        $indexes = [];
        foreach ($entities as $entity => ['controllers' => $controllers, 'fields' => $fields]) {
            $name = self::name($entity);
            if (strlen($name) > 48 || count(array_keys($names, $name, true)) > 1) {
                $name = substr($name, 0, 39) . '_' . hash('crc32b', $entity);
            }
            try {
                [$index, $paths] = $this->index($name, $entity, $fields);
                $indexes[$entity] = new AdminIndex($entity, $controllers, $index, $paths);
            } catch (InvalidDefinition $e) {
                $indexes[$entity] = new AdminIndex($entity, $controllers, skipped: implode(' ', $e->violations));
            }
        }

        return $indexes;
    }

    /**
     * What the controllers of each entity search. There is no user and no request while they are asked, so a page and a command get one answer.
     *
     * @return array<class-string, array{controllers: list<string>, fields: list<string>|null}> null = the search is switched off
     */
    private function searchFields(): array
    {
        $token = $this->tokens?->getToken();
        $this->tokens?->setToken(null);
        $requests = [];
        while (($request = $this->requests?->pop()) !== null) {
            $requests[] = $request;
        }
        try {
            $entities = [];
            foreach (array_keys($this->controllers->getProvidedServices()) as $id) {
                try {
                    $controller = $this->controllers->get($id);
                } catch (\Throwable) {
                    $controller = $id; // it needs the search itself, or something only a request has: its class still names the entity
                }
                if (!is_a($controller, CrudControllerInterface::class, true)) {
                    continue;
                }
                /** @var class-string $entity */
                $entity = $controller::getEntityFqcn();
                $known = $entities[$entity] ?? ['controllers' => [], 'fields' => null];
                $known['controllers'][] = is_string($controller) ? $controller : $controller::class;
                foreach ($this->configured($controller) as $fields) {
                    if ($fields !== null) {
                        // a list without names searches every property of the entity
                        $known['fields'] = array_values(array_unique([...$known['fields'] ?? [], ...($fields === [] ? [self::EVERY] : $fields)]));
                    }
                }
                $entities[$entity] = $known;
            }
        } finally {
            $this->tokens?->setToken($token);
            foreach (array_reverse($requests) as $request) {
                $this->requests?->push($request);
            }
        }
        ksort($entities);

        return $entities;
    }

    /**
     * The search fields a controller sets under each dashboard (EasyAdmin hands the dashboard's settings to it).
     *
     * @param CrudControllerInterface<object>|class-string<CrudControllerInterface<object>> $controller
     *
     * @return list<list<string>|null>
     */
    private function configured(CrudControllerInterface|string $controller): array
    {
        $fields = [];
        $dashboards = array_keys($this->dashboards->getProvidedServices());
        foreach ($dashboards === [] ? [null] : $dashboards as $id) {
            try {
                $dashboard = $id === null ? null : $this->dashboards->get($id);
                $crud = $dashboard instanceof DashboardControllerInterface ? $dashboard->configureCrud() : Crud::new();
                $searched = is_string($controller) ? [] : $controller->configureCrud($crud)->getAsDto()->getSearchFields();
                $fields[] = $searched === null ? null : array_values($searched);
            } catch (\Throwable) {
                $fields[] = []; // it depends on the request or the user: every property, as EasyAdmin's default
            }
        }

        return $fields;
    }

    /**
     * @param class-string      $entity
     * @param list<string>|null $searched
     *
     * @return array{IndexDefinition, array<string, string>}
     */
    private function index(string $name, string $entity, ?array $searched): array
    {
        if (in_array($entity, $this->exclude, true)) {
            throw new InvalidDefinition($name, ['excluded by the configuration']);
        }
        if ($searched === null) {
            throw new InvalidDefinition($name, ['the search of its controller is switched off']);
        }
        $manager = $this->doctrine->getManagerForClass($entity);
        if (!$manager instanceof EntityManagerInterface || $manager->getConnection() !== $this->doctrine->getConnection($this->connection)) {
            throw new InvalidDefinition($name, [sprintf('it is not on the database connection "%s"', $this->connection)]);
        }
        $metadata = $manager->getClassMetadata($entity);
        if ($metadata->isIdentifierComposite || !$metadata->hasField($metadata->getSingleIdentifierFieldName())) {
            throw new InvalidDefinition($name, ['its id is not one plain column']);
        }

        $source = new EntitySource($manager, $entity);
        $texts = [];
        $paths = [];
        foreach (array_unique(array_merge(...array_map(static fn(string $path): array => $path === self::EVERY ? $metadata->getFieldNames() : [$path], $searched))) as $path) {
            $text = self::text($manager, $metadata, $path);
            if ($text === null || count($texts) === self::MAX_FIELDS) {
                continue;
            }
            $field = self::field($path, $texts);
            try {
                $source->add($field, $path);
            } catch (InvalidDefinition) {
                continue; // joined in a way the source cannot follow
            }
            $texts[$field] = $text;
            $paths[$path] = $field;
        }
        if ($texts === []) {
            throw new InvalidDefinition($name, ['it has no text property to search']);
        }

        $builder = $source->applyTo(IndexDefinition::builder($name))->sync(SyncMode::Queue)->language($this->language);
        $first = array_search('name', $texts, true);
        $first = $first === false ? array_key_first($texts) : $first;
        foreach ($texts as $field => $kind) {
            $weight = $field === $first ? Weight::A : ($kind === 'long' ? Weight::D : Weight::B);
            $builder->field($field, $weight, fuzzy: $kind === 'name', code: $kind === 'code', contains: true);
        }

        return [$builder->build(), $paths];
    }

    /**
     * What kind of text a property holds: a name (searched with typos), a code, or a long text; null when the index does not take it.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function text(EntityManagerInterface $manager, ClassMetadata $metadata, string $path): ?string
    {
        $property = $path;
        while (!$metadata->hasField($property)) {
            [$association, $property] = explode('.', $property, 2) + [1 => ''];
            if ($property === '' || !$metadata->hasAssociation($association)) {
                return null;
            }
            $metadata = $manager->getClassMetadata($metadata->getAssociationTargetClass($association));
        }
        $mapping = $metadata->getFieldMapping($property);

        return match (true) {
            !in_array($mapping->type, self::TEXT, true), preg_match(self::SECRET, implode('.', array_map(Identifier::snake(...), explode('.', $path)))) === 1 => null,
            !in_array($mapping->type, ['string', 'ascii_string', 'citext'], true), ($mapping->length ?? 255) > 255 => 'long',
            preg_match(self::CODE, Identifier::snake($property)) === 1 => 'code',
            default => 'name',
        };
    }

    /**
     * The field name of a property path: `family.name` is `family_name`.
     *
     * @param array<string, string> $taken
     */
    private static function field(string $path, array $taken): string
    {
        $name = substr((string) preg_replace('/[^a-z0-9]+/', '_', Identifier::snake($path)), 0, 40);

        // `id` is the id column of the source
        return $name === 'id' || $name === '' || isset($taken[$name]) || preg_match('/^[a-z_]/', $name) !== 1 ? sprintf('f%d_%s', count($taken) + 1, $name) : $name;
    }

    private static function name(string $entity): string
    {
        return self::PREFIX . trim((string) preg_replace('/[^a-z0-9]+/', '_', Identifier::snake(substr((string) strrchr('\\' . $entity, '\\'), 1))), '_');
    }
}
