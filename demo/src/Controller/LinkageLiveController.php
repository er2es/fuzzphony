<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\LiveChanges;
use Doctrine\DBAL\Exception as DbalException;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Live changes (experimental, opt-in): change a demo person row and watch the worker's incremental cycle pick it up. The writes follow
 * DEMO_ALLOW_LIVE (off on a public bind, and the database role has no write grant then), are POSTs with a token, twelve a minute for each client
 * address, and touch only the person rows of the linkage data.
 */
final class LinkageLiveController extends AbstractController
{
    #[Route('/linkage/live', name: 'linkage_live', methods: ['GET'])]
    public function __invoke(Request $request, LiveChanges $live): Response
    {
        $session = $request->getSession();
        $state = $session->get('live_change');
        $from = $request->query->getInt('row');
        $row = $from > 0 ? $live->row($from) : null;
        // a guided try: "leave" fills the form with another person's values (Save then moves the row out of its cluster), "copy" only points at the copy button
        $try = $row !== null && in_array($request->query->get('try'), ['copy', 'leave'], true) ? (string) $request->query->get('try') : null;
        if ($try === 'leave' && $row !== null) {
            $row = [...$row, 'name' => 'Nemes Aranka', 'birth_date' => '1961-07-02', 'birth_place' => 'Pécs', 'mother_name' => 'Szabó Ilona', 'tax_id' => ''];
        }
        $flash = $session->getFlashBag()->get('live_change');

        return $this->render('linkage_live.html.twig', [
            'allowed' => $live->allowed(), 'ready' => $live->ready(), 'examples' => $live->examples(), 'fields' => LiveChanges::FIELDS, 'row' => $row, 'try' => $try, 'rowId' => $from > 0 ? $from : null,
            'status' => is_array($state) ? $live->status($state) : null, 'flash' => $flash[0] ?? null,
        ]);
    }

    /** The panel only (polled by sync_controller.js until the worker has handled the change). */
    #[Route('/linkage/live/status', name: 'linkage_live_status', methods: ['GET'])]
    public function status(Request $request, LiveChanges $live): Response
    {
        $state = $request->getSession()->get('live_change');

        return $this->render('linkage_live/_status.html.twig', ['status' => is_array($state) ? $live->status($state) : null]);
    }

    #[Route('/linkage/live/change', name: 'linkage_live_change', methods: ['POST'])]
    public function change(
        Request $request,
        LiveChanges $live,
        #[Autowire(service: 'limiter.fuzzphony_live_changes')]
        RateLimiterFactoryInterface $limiter,
    ): Response {
        if (!$this->isCsrfTokenValid('live_change', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
        $session = $request->getSession();
        $back = fn(?int $row = null): Response => $this->redirect($this->generateUrl('linkage_live', $row ? ['row' => $row] : []), Response::HTTP_SEE_OTHER); // keep_scroll_controller.js restores the reader's position
        if (!$live->allowed()) {
            return new Response('Live changes are off in this demo (DEMO_ALLOW_LIVE=1 enables them).', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $session->getFlashBag()->add('live_change', 'Too many changes: the demo allows a few a minute. Wait a moment and try again.');

            return $back();
        }
        $action = (string) $request->request->get('action', '');
        $id = $request->request->getInt('id');
        $input = $request->request->all();
        [$fields, $error] = LiveChanges::clean($input);
        if (!\in_array($action, ['insert', 'update', 'delete'], true) || ($action !== 'insert' && $id < 1)) {
            return new Response('Unknown action.', Response::HTTP_BAD_REQUEST);
        }
        if ($action !== 'delete' && $error !== '') {
            $session->getFlashBag()->add('live_change', $error);

            return $back($id > 0 ? $id : null);
        }
        $row = $action === 'insert' ? null : $live->row($id);
        if ($action !== 'insert' && $row === null) {
            $session->getFlashBag()->add('live_change', 'There is no person row with that id.');

            return $back();
        }
        if ($action === 'delete' && !$row['live']) {
            $session->getFlashBag()->add('live_change', 'Only rows added on this page can be deleted (the seeded rows are the register of the other pages).');

            return $back($id);
        }
        try {
            $session->set('live_change', $live->change($action, $action === 'insert' ? null : $id, $fields));
        } catch (DbalException | FuzzphonyException) {
            $session->getFlashBag()->add('live_change', 'The change could not be written: this database user may not write the person rows (the stack was started with DEMO_ALLOW_LIVE off, or before it existed).');

            return $back();
        }

        return $back();
    }
}
