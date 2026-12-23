<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use Symfony\Component\DomCrawler\Crawler;

/** What a user sees on a list page: the rows in their order, and the number of results. */
final readonly class Listing
{
    /**
     * @param list<string> $ids
     * @param list<string> $rows the first column of every row
     */
    private function __construct(public int $status, public array $ids, public array $rows, public int $total) {}

    public static function read(int $status, Crawler $page): self
    {
        $ids = $rows = [];
        foreach ($page->filter('tr[data-id]') as $row) {
            $row = new Crawler($row);
            $ids[] = (string) $row->attr('data-id');
            $rows[] = $row->filter('td[data-column]')->first()->text();
        }
        $counter = $page->filter('.list-pagination-counter');

        return new self($status, $ids, $rows, $counter->count() === 0 ? 0 : (int) preg_replace('/\D+/', '', $counter->text()));
    }
}
