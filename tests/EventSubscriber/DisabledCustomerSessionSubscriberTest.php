<?php

namespace App\Tests\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\DisabledCustomerSessionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Unit tests for the "disabled while logged in" listener. The full browser
 * flow is covered by DisabledAccountTest.
 */
class DisabledCustomerSessionSubscriberTest extends TestCase
{
    public function testItListensToTheKernelRequestEvent(): void
    {
        $this->assertArrayHasKey(KernelEvents::REQUEST, DisabledCustomerSessionSubscriber::getSubscribedEvents());
    }

    public function testDisabledUserIsLoggedOutAndRedirectedToLogin(): void
    {
        $tokenStorage = new TokenStorage();
        $disabled = $this->makeUser(false);
        $tokenStorage->setToken(new UsernamePasswordToken($disabled, 'main', $disabled->getRoles()));
        $request = $this->requestWithSession();
        $request->getSession()->set('marker', 'value');

        $event = $this->mainRequestEvent($request);
        $this->makeSubscriber($disabled, $tokenStorage)->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/login', $response->getTargetUrl());
        $this->assertNull($tokenStorage->getToken());
        $this->assertNull($request->getSession()->get('marker'), 'The session is invalidated.');
    }

    public function testEnabledUserIsLeftAlone(): void
    {
        $tokenStorage = new TokenStorage();
        $enabled = $this->makeUser(true);
        $tokenStorage->setToken(new UsernamePasswordToken($enabled, 'main', $enabled->getRoles()));

        $event = $this->mainRequestEvent($this->requestWithSession());
        $this->makeSubscriber($enabled, $tokenStorage)->onKernelRequest($event);

        $this->assertNull($event->getResponse());
        $this->assertNotNull($tokenStorage->getToken());
    }

    public function testAnonymousAndNonAppUsersAreLeftAlone(): void
    {
        foreach ([null, new InMemoryUser('someone', 'secret')] as $user) {
            $event = $this->mainRequestEvent($this->requestWithSession());
            $this->makeSubscriber($user, new TokenStorage())->onKernelRequest($event);

            $this->assertNull($event->getResponse());
        }
    }

    public function testSubRequestsAreIgnored(): void
    {
        $disabled = $this->makeUser(false);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new RequestEvent($kernel, $this->requestWithSession(), HttpKernelInterface::SUB_REQUEST);

        $this->makeSubscriber($disabled, new TokenStorage())->onKernelRequest($event);

        $this->assertNull($event->getResponse());
    }

    public function testDisabledUserWithoutASessionStillGetsRedirected(): void
    {
        $tokenStorage = new TokenStorage();
        $disabled = $this->makeUser(false);

        $event = $this->mainRequestEvent(Request::create('/profile'));
        $this->makeSubscriber($disabled, $tokenStorage)->onKernelRequest($event);

        $this->assertInstanceOf(RedirectResponse::class, $event->getResponse());
    }

    private function makeSubscriber(?UserInterface $user, TokenStorage $tokenStorage): DisabledCustomerSessionSubscriber
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnMap([['app_login', [], UrlGeneratorInterface::ABSOLUTE_PATH, '/login']]);

        return new DisabledCustomerSessionSubscriber($security, $tokenStorage, $urlGenerator);
    }

    private function mainRequestEvent(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function requestWithSession(): Request
    {
        $request = Request::create('/profile');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function makeUser(bool $enabled): User
    {
        return (new User())
            ->setEmail('dana.khelifi@example.com')
            ->setFirstName('Dana')
            ->setLastName('Khelifi')
            ->setPassword('not-a-real-hash')
            ->setEnabled($enabled);
    }
}
