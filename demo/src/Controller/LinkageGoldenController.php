<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\GoldenDesk;
use App\Service\Linkage as LinkageService;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\RecordLinkage\Golden\CsvCell;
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
        if (!$golden->exportAllowed()) {
            return new Response('The golden-record download is off in this demo (DEMO_ALLOW_EXPORT=1 enables it).', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        // the access gate runs at the first read: take it here, before the 200 and the first byte are sent
        $rows = $golden->export($profile, $cluster);
        try {
            $rows->valid();
        } catch (FuzzphonyException $e) {
            return new Response($e->getMessage(), Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $response = new StreamedResponse(static function () use ($rows, $format): void {
            $out = fopen('php://output', 'wb');
            $header = false;
            for (; $rows->valid(); $rows->next()) {
                $row = $rows->current();
                if ($format === 'jsonl') {
                    fwrite($out, json_encode($row, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n");
                    continue;
                }
                if (!$header) {
                    fputcsv($out, array_keys($row), ',', '"', '');
                    $header = true;
                }
                fputcsv($out, CsvCell::row($row), ',', '"', '');
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', $format === 'jsonl' ? 'application/x-ndjson; charset=utf-8' : 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="golden-%s%s.%s"', $profile, $cluster === null ? '' : '-' . $cluster, $format));
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }
}
