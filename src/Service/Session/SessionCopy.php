<?php

declare(strict_types=1);

namespace App\Service\Session;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionUtils;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Lets a request nobody is waiting for finish on a copy of the session.
 *
 * PHP locks the session file from the moment a request opens it until it is
 * done, so everything one browser asks for is answered one after the other. For
 * the page a person clicked on that is right. For a list read in the background
 * it means that the click made meanwhile waits for it.
 *
 * So the real session is closed, which lets the next request in, and what was
 * in it is put into the request again as a session of its own in memory. The
 * rest of the request reads it like any other: who is signed in, the tokens of
 * the forms it draws. What it WRITES goes nowhere, and that is the point:
 *
 * - Symfony stores the signed-in user again at the end of every request. Had
 *   the reader signed out meanwhile, that would sign them back in.
 * - Flash messages are taken out as they are drawn. A list nobody may ever look
 *   at would swallow the message meant for the next page, so the copy has none.
 *
 * Not for a request that has something to store. Do that first, and make the
 * form tokens it will draw: one made on the copy is not there when it comes back.
 */
final class SessionCopy
{
    /** Whether the request now runs on a copy. */
    public function continueOn(Request $request): bool
    {
        if (false === $request->hasSession(true)) {
            return false;
        }

        $session = $request->getSession();

        // Only a session the browser already has, with somebody signed in. A
        // sign-in made in this very request (remember me) has yet to be stored
        // and its cookie sent.
        if (false === $session->isStarted()
            || $session->getId() !== $request->cookies->get($session->getName())
            || false === $session->has('_security_main')) {
            return false;
        }

        $copy = new Session(new MockArraySessionStorage($session->getName()));
        $copy->setId($session->getId());
        $copy->replace($session->all());

        $session->save();
        // PHP queued the session cookie when it opened the session. Symfony
        // takes it back when it closes one, and it will only ever see the copy
        // close. Sent late, it would undo a sign-in made meanwhile.
        SessionUtils::popSessionCookie($session->getName(), $session->getId());

        $request->setSession($copy);

        return true;
    }
}
