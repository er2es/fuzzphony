<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\DemoUser;
use App\Service\TenantSample;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\RecordLinkage\LinkResult;
use Fuzzphony\RecordLinkage\Review\ReviewPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The tenant sample of the Linkage dropdown: the Security page's story for record linkage. Two companies share one tenant-scoped linkage
 * index (`lk_tenant_people`, profile `tenant_person`); the viewer's company is the tenant and `mother_name` is granted to ROLE_HR. The
 * page makes the real calls as the chosen viewer (a lookup, the same lookup without the hidden field, a lookup of the other company's
 * person, the review queue, the subject report of the other company's key) and the same reads as each company's operator, and checks in
 * the demo's own table that no key of the other company came back.
 */
final class LinkageSecurityController extends AbstractController
{
    private const int LIMIT = 8;

    #[Route('/linkage/security', name: 'linkage_security')]
    public function page(
        Request $request,
        TenantSample $sample,
        Fuzzphony $fuzzphony,
        AuthorizationCheckerInterface $checker,
        #[Autowire(service: 'limiter.fuzzphony_search')]
        RateLimiterFactoryInterface $limiter,
    ): Response {
        $user = $this->getUser();
        $viewer = $user instanceof DemoUser ? $user : null;
        if ($viewer !== null && $request->query->getBoolean('reset') && $request->hasSession()) {
            $limiter->create($viewer->getUserIdentifier())->reset();

            return $this->redirectToRoute('linkage_security', ['as' => $viewer->getUserIdentifier()], Response::HTTP_SEE_OTHER);
        }

        if ($viewer !== null) {
            // the page's five gated calls start from a fresh count: the bucket is the one the Security page charges, so a reload or a visit
            // there a moment ago would otherwise put this page over the limit
            $limiter->create($viewer->getUserIdentifier())->reset();
        }

        $available = $sample->available();
        $subjects = $available ? $sample->subjects() : [];
        $ready = count($subjects) === 2;
        $company = $viewer?->getCompany() ?? 0;
        $own = $viewer !== null && $ready ? ($subjects[$company] ?? null) : null;
        $foreign = $own !== null ? $subjects[$company === 1 ? 2 : 1] : null;

        $allowed = $forbidden = [];
        if ($viewer !== null && $checker->isGranted('FUZZPHONY_SEARCH', 'lk_tenant_people')) {
            foreach ($fuzzphony->definition('lk_tenant_people')->fields as $field) {
                if ($field->granted === null || $checker->isGranted($field->granted, 'lk_tenant_people')) {
                    $allowed[] = $field->name;
                } else {
                    $forbidden[$field->name] = $field->granted;
                }
            }
        }

        $viewerCalls = null;
        if ($own !== null && $foreign !== null) {
            $withHidden = $own['probe'] + [TenantSample::HIDDEN => $own['hiddenValue']];
            $full = $sample->attempt(static fn(): LinkResult => $sample->asViewer()->match($own['probe']));
            $part = $sample->attempt(static fn(): LinkResult => $sample->asViewer()->match($withHidden));
            $other = $sample->attempt(static fn(): LinkResult => $sample->asViewer()->match($foreign['probe']));
            $review = $sample->attempt(static fn(): ReviewPage => $sample->asViewer()->reviewQueue(10));
            $subject = $sample->attempt(static fn(): array => $sample->asViewer()->subjectReport($foreign['key'])->toArray());
            $viewerCalls = [
                'full' => $this->lookup($sample, $full, $company),
                'partial' => $this->lookup($sample, $part, $company),
                'foreign' => $this->lookup($sample, $other, $company),
                'review' => $this->review($sample, $review, $company),
                'subject' => $this->subject($sample, $subject, $company, $foreign['key']),
            ];
            $viewerCalls['hiddenIgnored'] = $viewerCalls['full']['ok'] && $viewerCalls['partial']['ok'] && $viewerCalls['full']['signature'] === $viewerCalls['partial']['signature'];
        }

        $operators = [];
        if ($ready) {
            foreach ([1, 2] as $t) {
                $o = $t === 1 ? 2 : 1;
                $review = $sample->attempt(static fn(): ReviewPage => $sample->asOperator($t)->reviewQueue(10));
                $cluster = $sample->attempt(static fn(): ?array => $sample->asOperator($t)->clusterOf($subjects[$t]['key'])?->toArray());
                $foreignCluster = $sample->attempt(static fn(): ?array => $sample->asOperator($t)->clusterOf($subjects[$o]['key'])?->toArray());
                $subjectOwn = $sample->attempt(static fn(): array => $sample->asOperator($t)->subjectReport($subjects[$t]['key'])->toArray());
                $subjectForeign = $sample->attempt(static fn(): array => $sample->asOperator($t)->subjectReport($subjects[$o]['key'])->toArray());
                $operators[$t] = [
                    'rows' => $sample->rows($t),
                    'review' => $this->review($sample, $review, $t),
                    'cluster' => $this->cluster($sample, $cluster, $t),
                    'foreignCluster' => $foreignCluster,
                    'foreignKey' => $subjects[$o]['key'],
                    'subject' => $this->subject($sample, $subjectOwn, $t, $subjects[$t]['key']),
                    'subjectForeign' => $this->subject($sample, $subjectForeign, $t, $subjects[$o]['key']),
                ];
            }
        }

        return $this->render('linkage_security.html.twig', [
            'viewers' => array_map(static fn(DemoUser $u) => $u->name, DemoUser::all()) + [DemoUser::ANONYMOUS => 'Anonymous'],
            'viewer' => $viewer,
            'viewerId' => $viewer?->getUserIdentifier() ?? DemoUser::ANONYMOUS,
            'companies' => DemoUser::COMPANIES,
            'available' => $available,
            'ready' => $ready,
            'subjects' => $subjects,
            'own' => $own,
            'foreign' => $foreign,
            'allowed' => $allowed,
            'forbidden' => $forbidden,
            'viewerCalls' => $viewerCalls,
            'operators' => $operators,
            'explain' => $ready ? $sample->explainRefusal($subjects[1]['probe']) : null,
            'limit' => self::LIMIT,
            'hidden' => TenantSample::HIDDEN,
        ]);
    }

    /**
     * @param array{ok: bool, value: mixed, error: string|null, message: string|null} $call
     *
     * @return array<string, mixed>
     */
    private function lookup(TenantSample $sample, array $call, int $tenant): array
    {
        if (!$call['ok'] || !$call['value'] instanceof LinkResult) {
            return ['ok' => false, 'error' => $call['error'], 'message' => $call['message']];
        }
        $r = $call['value'];
        $companies = $sample->tenants(array_map(static fn($c) => $c->id, $r->candidates));
        $rows = [];
        foreach ($r->candidates as $c) {
            $rows[] = [
                'id' => $c->id, 'company' => $companies[(int) $c->id] ?? null, 'p' => $c->probability, 'verdict' => $c->verdict->value,
                'evidence' => array_values(array_map(static fn($f) => $f->name, array_filter($c->fields, static fn($f): bool => $f->level !== 'missing' && !str_starts_with($f->name, 'rule:')))),
            ];
        }

        return [
            'ok' => true, 'rows' => $rows, 'ignored' => $r->ignored, 'foreignRows' => count(array_filter($rows, static fn(array $x): bool => $x['company'] !== $tenant)),
            'signature' => md5(json_encode(array_map(static fn(array $x): array => [$x['id'], round($x['p'], 6)], $rows), \JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param array{ok: bool, value: mixed, error: string|null, message: string|null} $call
     *
     * @return array<string, mixed>
     */
    private function review(TenantSample $sample, array $call, int $tenant): array
    {
        if (!$call['ok'] || !$call['value'] instanceof ReviewPage) {
            return ['ok' => false, 'error' => $call['error'], 'message' => $call['message']];
        }
        $keys = [];
        foreach ($call['value']->pairs as $p) {
            $keys[] = $p->a;
            $keys[] = $p->b;
        }
        $companies = $sample->tenants($keys);

        return [
            'ok' => true, 'pairs' => count($call['value']->pairs), 'keys' => count(array_unique($keys)),
            'foreign' => count(array_filter(array_unique($keys), static fn($k): bool => ($companies[(int) $k] ?? null) !== $tenant)),
            'first' => array_slice(array_map(static fn($p): array => ['a' => $p->a, 'b' => $p->b, 'p' => $p->probability], $call['value']->pairs), 0, 3),
        ];
    }

    /**
     * @param array{ok: bool, value: mixed, error: string|null, message: string|null} $call
     *
     * @return array<string, mixed>
     */
    private function cluster(TenantSample $sample, array $call, int $tenant): array
    {
        if (!$call['ok'] || !is_array($call['value'])) {
            return ['ok' => $call['ok'], 'size' => 0, 'foreign' => 0, 'error' => $call['error'], 'message' => $call['message']];
        }
        $companies = $sample->tenants($call['value']['members']);

        return [
            'ok' => true, 'size' => $call['value']['size'], 'id' => $call['value']['cluster_id'],
            'foreign' => count(array_filter($call['value']['members'], static fn($k): bool => ($companies[(int) $k] ?? null) !== $tenant)),
        ];
    }

    /**
     * @param array{ok: bool, value: mixed, error: string|null, message: string|null} $call
     *
     * @return array<string, mixed>
     */
    private function subject(TenantSample $sample, array $call, int $tenant, int $key): array
    {
        if (!$call['ok'] || !is_array($call['value'])) {
            return ['ok' => false, 'error' => $call['error'], 'message' => $call['message'], 'key' => $key];
        }
        $v = $call['value'];
        $others = array_merge(array_column($v['pairs'], 'other'), array_column($v['review'], 'other'), array_column($v['decisions'], 'other'), $v['cluster']['members'] ?? []);
        $companies = $sample->tenants($others);

        return [
            'ok' => true, 'key' => $key, 'cluster' => $v['cluster']['size'] ?? 0, 'pairs' => count($v['pairs']), 'review' => count($v['review']), 'decisions' => count($v['decisions']),
            'foreign' => count(array_filter(array_unique($others), static fn($k): bool => ($companies[(int) $k] ?? null) !== $tenant)),
        ];
    }
}
