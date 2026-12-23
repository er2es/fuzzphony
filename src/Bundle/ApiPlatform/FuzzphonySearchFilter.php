<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\ApiPlatform;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Fuzzphony\Bridge\Doctrine\EntityLoader;
use Fuzzphony\Bridge\Doctrine\RankedIds;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Search\ActorResolver;
use Fuzzphony\Core\Search\Hit;

/**
 * Relevance search for API Platform collections:
 *
 *   #[ApiFilter(FuzzphonySearchFilter::class)]            // GET /products?q=wireles mouse
 *   #[ApiFilter(FuzzphonySearchFilter::class, arguments: ['parameterName' => 'search', 'profile' => 'popular'])]
 *
 * Restricts the collection to the best matches (at most $maxResults) and orders by score,
 * so pagination, other filters and serialization keep working as usual.
 */
final readonly class FuzzphonySearchFilter implements FilterInterface
{
    /** @internal */
    public function __construct(
        private Fuzzphony $fuzzphony,
        private string $parameterName = 'q',
        private string $profile = 'default',
        private int $maxResults = 500,
        private ?ActorResolver $actors = null,
        /** The index to search; default: the index of the resource's entity. Several indexes over one entity: name the one (#[ApiFilter(FuzzphonySearchFilter::class, arguments: ['index' => 'products_admin'])]). */
        private ?string $index = null,
    ) {}

    /** @param array<string, mixed> $context */
    #[\Override]
    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $filters = $context['filters'] ?? null;
        $text = is_array($filters) ? ($filters[$this->parameterName] ?? null) : null;
        if (!is_string($text) || trim($text) === '' || !$this->fuzzphony->registry()->has($this->index ?? $resourceClass)) {
            return;
        }

        $search = $this->fuzzphony->in($this->index ?? $resourceClass)->query($text)->profile($this->profile)->limit(min(1000, max(1, $this->maxResults)));
        if ($this->actors !== null) {
            $search = $search->asActor($this->actors->resolve()); // an ActorRequired becomes a 403 in SearchExceptionListener
        }
        $result = $search->get();
        $metadata = $queryBuilder->getEntityManager()->getClassMetadata($resourceClass);
        $idField = $metadata->getSingleIdentifierFieldName();
        $matching = EntityLoader::fittingIds($metadata, $idField, array_map(static fn(Hit $hit): int|string => $hit->id, EntityLoader::hitsOfClass($this->fuzzphony, $result->hits, $resourceClass))); // an id that cannot be an id of the entity matches nothing

        RankedIds::only($queryBuilder, $idField, $matching, $queryNameGenerator->generateParameterName('fuzzphony_ids'));
        if ($matching !== []) {
            RankedIds::order($queryBuilder, $idField, RankedIds::positions($matching), $queryNameGenerator->generateParameterName('fuzzphony_rank'));
        }
    }

    /** @return array<string, array{property?: string, type?: string, required?: bool, description?: string, strategy?: string, is_collection?: bool, schema?: array<string, mixed>}> */
    #[\Override]
    public function getDescription(string $resourceClass): array
    {
        return [
            $this->parameterName => [
                'type' => 'string',
                'required' => false,
                'description' => 'Relevance search: typo tolerant, accent insensitive. Supports "phrases", -exclusions, OR, prefix* and field:value.',
            ],
        ];
    }
}
