<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The Linkage lines of `fuzzphony:doctor` (weights, retention, erasure block list, pepper, run-time tables...), once per 30 s. */
final readonly class LinkageDoctor
{
    public function __construct(
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        private ConsoleRunner $console,
    ) {}


    /**
     * The Linkage lines of `fuzzphony:doctor` (weights, retention, erasure block list, pepper, run-time tables...), as printed, once per 30 s.
     * The Doctor page and the Privacy tab both read them: one source for the opt-in linkage checks.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $item = $this->cache->getItem('linkage_doctor');
        if (!$item->isHit()) {
            [, $text] = $this->console->run(['command' => 'fuzzphony:doctor']);
            $lines = [];
            foreach (preg_split('/\R/', $text) ?: [] as $line) {
                if (str_contains($line, 'Linkage') && preg_match('/^\s*(✔|✘|!|⚠)/u', $line) === 1) {
                    $lines[] = trim((string) preg_replace('/\s{2,}/', '  ', $line));
                }
            }
            $item->set(array_values(array_unique($lines)));
            $item->expiresAfter(30);
            $this->cache->save($item);
        }
        /** @var list<string> $lines */
        $lines = $item->get();

        return $lines;
    }
}
