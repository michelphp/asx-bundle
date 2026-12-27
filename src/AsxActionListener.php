<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

// Checks the action sent by the client, stores the ones given by the answer.
// The check is the last thing before the controller: the firewall, the listeners and the attributes of the application
// see a normal request and keep the first word. What they refuse or answer themselves is not a used action.
// The session is the one of Symfony, wherever the application stores it.
// Does nothing for a request without token whose answer gives none.
final class AsxActionListener
{
    // After every other listener of kernel.controller_arguments
    public const CHECK_PRIORITY = -1000;
    // After the listeners of the application, before Symfony saves the session (-1000)
    public const STORE_PRIORITY = -900;

    // Attributes of the main request
    private const CLAIMED = '_asx_claimed';
    private const ACCEPTED = '_asx_accepted';

    // One answer in PURGE deletes the expired sessions
    private const PURGE = 100;

    /**
     * @param \Closure(): AsxActionHandler $handler
     * @param int $lifetime      seconds without activity before the links of a session expire
     * @param int $guestLifetime same, for a visitor who arrives without session and has not done anything yet
     */
    public function __construct(
        private readonly \Closure $handler,
        private readonly AsxActions $actions,
        private readonly int $lifetime,
        private readonly int $guestLifetime,
    ) {
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $action = $request->attributes->get(AsxGateway::ACTION_ATTRIBUTE);
        if (!$event->isMainRequest() || $action === null) {
            return;
        }

        $session = $request->hasPreviousSession() ? $this->session($request) : '';
        // Link given without session: whoever holds it can follow it, but with a session it changes nothing
        // (another site could have sent its own link)
        $isAllowed = $action['kind'] === AsxActionHandler::GUEST
            ? $session === '' || $request->isMethod('GET')
            : $session !== '' && hash_equals($action['fingerprint'], $session);
        if (!$isAllowed) {
            throw new GoneHttpException('ASX action given to another session.');
        }

        if ($action['once']) {
            // Before the controller: of two clicks at the same time, only one runs
            if (!($this->handler)()->claim($action['context'], $action['number'])) {
                throw new ConflictHttpException('ASX action already done.');
            }
            $request->attributes->set(self::CLAIMED, true);
        }
        $request->attributes->set(self::ACCEPTED, true);
        ($this->handler)()->touch($action['context'], time() + $this->lifetime);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $action = $request->attributes->get(AsxGateway::ACTION_ATTRIBUTE);

        // Refused by the controller (invalid form...): the user corrects and sends it again.
        // After an error 5xx, nobody knows what was done: it stays used
        $status = $response instanceof AsxResponse ? $response->getEnvelope()['status'] : $response->getStatusCode();
        if ($request->attributes->get(self::CLAIMED) && $status >= 400 && $status < 500) {
            $request->attributes->remove(self::CLAIMED);
            ($this->handler)()->release($action['context'], $action['number']);
        }

        // Login, logout: Symfony changed the session, the links of the old one are already refused. Deleted now if the
        // controller did it, at their expiration if it was the firewall
        if ($request->attributes->get(self::ACCEPTED) && $action['kind'] === AsxActionHandler::SESSION && $action['fingerprint'] !== $this->session($request)) {
            ($this->handler)()->forget($action['fingerprint']);
        }

        $given = $this->actions->take($request);
        if ($given === null) {
            return;
        }

        $session = $this->session($request);
        // Visitor without session who goes on, or whose action was redirected: same owner
        $origin = $action ?? $request->attributes->get(AsxGateway::ORIGIN_ATTRIBUTE);
        $guest = ($origin['kind'] ?? null) === AsxActionHandler::GUEST ? $origin['owner'] : null;
        $isKnown = $request->hasPreviousSession() || $request->attributes->get(self::ACCEPTED) || $guest !== null;
        $isGuest = $session === '';
        ($this->handler)()->save(
            hash('sha256', $given['context']),
            $isGuest ? AsxActionHandler::GUEST : AsxActionHandler::SESSION,
            $session,
            $given['actions'],
            time() + ($isKnown ? $this->lifetime : $this->guestLifetime),
            $isGuest ? $guest : null,
        );
        // The links are personal, and dead after a while: never kept by a cache
        $response->headers->set('Cache-Control', 'no-store, private');

        if (random_int(1, self::PURGE) === 1) {
            ($this->handler)()->purge();
        }
    }

    // Session the browser holds after this request, hashed; empty: none
    private function session(Request $request): string
    {
        if (!$request->hasSession()) {
            return '';
        }
        $session = $request->getSession();
        if (!$session->isStarted()) {
            if (!$request->hasPreviousSession()) {
                return '';
            }
            $session->start();
        }
        // Symfony does not send an empty session to the browser, and removes the one it had (logout)
        $isEmpty = $session instanceof Session ? $session->isEmpty() : $session->all() === [];

        return $isEmpty ? '' : hash('sha256', $session->getId());
    }
}
