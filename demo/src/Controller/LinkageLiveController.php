<?php

declare(strict_types=1);

namespace App\Controller;

use App\Observability\StreamGate;
use App\Service\LiveChanges;
use Doctrine\DBAL\Exception as DbalException;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Live changes (experimental, opt-in): change a demo person row and watch the worker's incremental cycle pick it up. The writes follow
 * DEMO_ALLOW_LIVE (off on a public bind, and the database role has no write grant then), are POSTs with a token, twelve a minute for each client
 * address, and touch only the person rows of the linkage data.
 */
final class LinkageLiveController extends AbstractController
{
    #[Route('/linkage/live', name: 'linkage_live', methods: ['GET'])]
    public function __invoke(
        Request $request,
        LiveChanges $live,
        #[Autowire('%env(bool:DEMO_LIVE_PUSH)%')]
        bool $push,
        #[Autowire('%env(int:DEMO_LIVE_PUSH_MAX)%')]
        int $pushMax,
    ): Response {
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
            'push' => $push, 'pushMax' => $pushMax, 'streamKey' => is_array($state) ? substr(md5($state['t0'] . '|' . $state['id']), 0, 12) : '',
        ]);
    }

    /** How long one stream lives: shorter than FPM's request_terminate_timeout (60 s), so a worker is never killed in the middle of a write. */
    public const int STREAM_SECONDS = 55;

    /**
     * Push mode (DEMO_LIVE_PUSH=1): the same panel as the poll, sent as Turbo Streams over Server-Sent Events once a second until the worker has
     * handled the change. A stream lives at most STREAM_SECONDS (the browser reconnects by itself), only DEMO_LIVE_PUSH_MAX streams run at the
     * same time (the rest are told to retry in 5 s, no PHP-FPM child is held for them), and once the final panel is sent the stream's last event
     * carries `id: done`: the reconnect that follows (Last-Event-ID) is answered 204, which makes the browser stop.
     */
    #[Route('/linkage/live/stream', name: 'linkage_live_stream', methods: ['GET'])]
    public function pushStream(
        Request $request,
        LiveChanges $live,
        Environment $twig,
        #[Autowire('%env(bool:DEMO_LIVE_PUSH)%')]
        bool $push,
        #[Autowire(service: 'app.stream_gate')]
        StreamGate $gate,
    ): Response {
        if (!$push) {
            return new Response('Push mode is off (DEMO_LIVE_PUSH=1 switches it on).', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $session = $request->getSession();
        $state = $session->get('live_change');
        $session->save(); // the session file lock is released before the stream starts: the visitor's other requests are not held up for a minute
        if (!is_array($state) || $request->headers->get('Last-Event-ID') === 'done') {
            return new Response('', Response::HTTP_NO_CONTENT);
        }
        $slot = $gate->acquire();
        $headers = ['Content-Type' => 'text/event-stream; charset=utf-8', 'Cache-Control' => 'no-cache, no-store', 'X-Accel-Buffering' => 'no'];
        if ($slot === null) {
            return new Response("retry: 5000\n: every stream is taken\n\n", Response::HTTP_OK, $headers);
        }

        return new StreamedResponse(function () use ($live, $twig, $state, $gate, $slot): void {
            try {
                ignore_user_abort(false);
                $deadline = microtime(true) + self::STREAM_SECONDS;
                $first = true;
                while (true) {
                    $status = $live->status($state);
                    $text = $status['done'] ? 'Done: the worker handled the change.' : 'Waiting for the worker.';
                    $message = ($first ? "retry: 2000\n" : '')
                        . self::event('live-panel', $twig->render('linkage_live/_status.html.twig', ['status' => $status]))
                        . self::event('live-announce', $text, $status['done'] ? 'done' : null);
                    $first = false;
                    echo $message . "\n";
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                    if ($status['done'] || connection_aborted() === 1 || microtime(true) >= $deadline) {
                        return;
                    }
                    sleep(1);
                }
            } finally {
                $gate->release($slot);
            }
        }, Response::HTTP_OK, $headers);
    }

    /** One Turbo Stream "update" as the data lines of a Server-Sent Event (the blank line that ends the event is added by the caller; an id line goes first). */
    private static function event(string $target, string $html, ?string $id = null): string
    {
        $lines = explode("\n", '<turbo-stream action="update" target="' . $target . '"><template>' . $html . '</template></turbo-stream>');

        return ($id === null ? '' : 'id: ' . $id . "\n") . 'data: ' . implode("\ndata: ", $lines) . "\n";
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
        $back = fn(?int $row = null): Response => $this->redirect($this->generateUrl('linkage_live', $row ? ['row' => $row] : []), Response::HTTP_SEE_OTHER);
        if (!$live->allowed()) {
            return new Response('Live changes are off in this demo (DEMO_ALLOW_LIVE=1 enables them).', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $session->getFlashBag()->add('live_change', 'Too many changes: the demo allows a few a minute. Try again in a moment.');

            return $back();
        }
        $action = (string) $request->request->get('action', '');
        $id = (int) $request->request->get('id'); // the form posts an empty id for an insert: getInt() throws on ''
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
