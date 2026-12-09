<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\GoldenDesk;
use App\Service\Linkage as LinkageService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The download of the golden records (CSV or JSON Lines), streamed one cluster at a time. */
final class LinkageGoldenController extends AbstractController
{
    #[Route('/linkage/golden/export', name: 'linkage_golden_export', methods: ['GET'])]
    public function __invoke(Request $request, GoldenDesk $golden): Response
    {
        $profile = (string) $request->query->get('profile', '');
        $format = $request->query->get('format') === 'jsonl' ? 'jsonl' : 'csv';
        $cluster = $request->query->has('cluster') && ctype_digit((string) $request->query->get('cluster')) ? (int) $request->query->get('cluster') : null;
        if (!in_array($profile, ['person', 'company'], true) || !$golden->enabled($profile)) {
            return new Response('Golden records are not on for this profile.', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $response = new StreamedResponse(static function () use ($golden, $profile, $cluster, $format): void {
            $out = fopen('php://output', 'wb');
            $header = false;
            foreach ($golden->export($profile, $cluster) as $row) {
                if ($format === 'jsonl') {
                    fwrite($out, json_encode($row, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n");
                    continue;
                }
                if (!$header) {
                    fputcsv($out, array_keys($row), ',', '"', '');
                    $header = true;
                }
                // a cell that starts with = + - @ is a formula in a spreadsheet: prefix it
                fputcsv($out, array_map(static fn($v): string => is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false ? "'" . $v : (string) $v, $row), ',', '"', '');
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', $format === 'jsonl' ? 'application/x-ndjson; charset=utf-8' : 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="golden-%s%s.%s"', $profile, $cluster === null ? '' : '-' . $cluster, $format));
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }
}
