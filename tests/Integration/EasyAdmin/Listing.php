<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Crawler;

/** What a user sees on a list page: the rows in their order, and the number of results. */
final readonly class Listing
{
    /**
     * @param list<string> $ids
     * @param list<string> $rows the first column of every row
     * @param list<string> $corrected the words the page marks, because the search was corrected to them
     */
    private function __construct(public int $status, public array $ids, public array $rows, public int $total, public array $corrected) {}

    public static function read(int $status, Crawler $page): self
    {
        $ids = $rows = [];
        foreach ($page->filter('tr[data-id]') as $row) {
            $row = new Crawler($row);
            $ids[] = (string) $row->attr('data-id');
            $rows[] = $row->filter('td[data-column]')->first()->text();
        }
        $counter = $page->filter('.list-pagination-counter');

        $marks = $page->filter('span[data-fuzzphony-words]');
        Assert::assertSame($marks->count(), $page->filter('script[src^="/bundles/fuzzphony/easyadmin-highlight.js?"]')->count(), 'The words and the script that marks them.');
        $corrected = $marks->count() === 0 ? [] : array_map(Coerce::str(...), (array) json_decode((string) $marks->attr('data-fuzzphony-words'), flags: \JSON_THROW_ON_ERROR));

        return new self($status, $ids, $rows, $counter->count() === 0 ? 0 : (int) preg_replace('/\D+/', '', $counter->text()), array_values($corrected));
    }
}
