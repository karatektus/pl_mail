<?php

declare(strict_types=1);

namespace App\Tests\Service\Session;

use App\Service\Session\SessionCopy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

/**
 * A background read finishes on a copy of the session: it lets go of the real
 * one, reads what was in it, and changes nothing in it (#1302).
 *
 * Two sessions on one file stand in for two requests of one browser.
 */
final class SessionCopyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/session-copy-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
    }

    public function testTheRequestReadsOnAndTheRealSessionIsClosed(): void
    {
        [$request, $real] = $this->request(['_security_main' => 'token', 'mail.list_sort' => 'oldest']);

        self::assertTrue(new SessionCopy()->continueOn($request));

        self::assertFalse($real->isStarted(), 'the lock is still held');
        self::assertNotSame($real, $request->getSession());
        self::assertSame($real->getId(), $request->getSession()->getId(), 'another id would send the browser a new cookie');
        self::assertSame('oldest', $request->getSession()->get('mail.list_sort'));
    }

    /**
     * Symfony stores the signed-in user again at the end of every request, so
     * one that began before the sign-out would undo it.
     */
    public function testASignOutMeanwhileStands(): void
    {
        [$request] = $this->request(['_security_main' => 'token']);

        new SessionCopy()->continueOn($request);

        $signOut = $this->open();
        $signOut->remove('_security_main');
        $signOut->save();

        $request->getSession()->set('_security_main', 'token');
        $request->getSession()->save();

        self::assertFalse($this->open()->has('_security_main'));
    }

    public function testAMessageForTheNextPageIsNeitherShownNorSwallowed(): void
    {
        [$request, $real] = $this->request(['_security_main' => 'token']);
        $real->getFlashBag()->add('success', 'Saved');

        new SessionCopy()->continueOn($request);

        $copy = $request->getSession();
        self::assertInstanceOf(Session::class, $copy);
        self::assertSame([], $copy->getFlashBag()->all());
        self::assertSame(['success' => ['Saved']], $this->open()->getFlashBag()->all());
    }

    public function testASessionWithoutASignedInUserIsLeftAlone(): void
    {
        [$request, $real] = $this->request(['mail.list_sort' => 'oldest']);

        self::assertFalse(new SessionCopy()->continueOn($request));
        self::assertSame($real, $request->getSession());
        self::assertTrue($real->isStarted());
    }

    /** Remember me signed them in just now: the session has yet to be stored and its cookie sent. */
    public function testASessionTheBrowserDoesNotHaveYetIsLeftAlone(): void
    {
        [$request, $real] = $this->request(['_security_main' => 'token']);
        $request->cookies->remove($real->getName());

        self::assertFalse(new SessionCopy()->continueOn($request));
        self::assertSame($real, $request->getSession());
    }

    /**
     * @param array<string, string> $attributes
     *
     * @return array{Request, Session}
     */
    private function request(array $attributes): array
    {
        $session = $this->open();
        $session->replace($attributes);

        $request = new Request(cookies: [$session->getName() => $session->getId()]);
        $request->setSession($session);

        return [$request, $session];
    }

    private function open(): Session
    {
        $session = new Session(new MockFileSessionStorage($this->directory));
        $session->setId('reader');
        $session->start();

        return $session;
    }
}
