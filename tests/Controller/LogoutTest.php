<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Functional tests for CSRF-protected logout.
 *
 * Logout uses Symfony's SameOriginCsrfTokenManager for the `logout` token id
 * (listed in config/packages/csrf.yaml under csrf_protection.stateless_token_ids).
 * A request is accepted when any of these hold:
 *   - Sec-Fetch-Site is `same-origin`, or Origin / Referer is same-origin;
 *   - a double-submit cookie or header matches the submitted token
 *     (assets/controllers/csrf_protection_controller.js does this in the browser).
 *
 * KernelBrowser does not send Origin or Sec-Fetch-Site on its own, but it
 * automatically sets HTTP_REFERER to the previous request URI. After visiting
 * `/`, submitting the logout form therefore carries a same-origin Referer, and
 * the placeholder token rendered by csrf_token('logout') (`csrf-token`) is
 * accepted — the same path a same-site form submit takes when the browser
 * sends Origin / Sec-Fetch-Site. Tests that simulate a cross-site CSRF attack
 * override HTTP_ORIGIN and HTTP_REFERER so the origin check fails.
 */
class LogoutTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $admin;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $hasher = $container->get(UserPasswordHasherInterface::class);
        $this->john = $this->makeUser($hasher, 'john.doe@example.com', 'John', 'Doe');
        $this->admin = $this->makeUser($hasher, 'admin@example.com', 'Admin', 'User', ['ROLE_ADMIN']);

        $this->em->persist($this->john);
        $this->em->persist($this->admin);
        $this->em->flush();
    }

    public function testHomeRendersLogoutFormInsteadOfAPlainLink(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[action="/logout"]');
        $this->assertSame('post', strtolower((string) $crawler->filter('form[action="/logout"]')->attr('method')));
        $tokenInput = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]');
        $this->assertSame('csrf-protection', $tokenInput->attr('data-controller'));
        $this->assertNotEmpty($tokenInput->attr('value'));
        $this->assertSelectorExists('form[action="/logout"] button[type="submit"]');
        $this->assertCount(0, $crawler->filter('a[href="/logout"], a[href*="/logout?"]'));
    }

    public function testGetLogoutWithoutTokenDoesNotLogTheUserOut(): void
    {
        $this->client->loginUser($this->john);
        $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/logout');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();
    }

    public function testPostLogoutWithoutTokenDoesNotLogTheUserOut(): void
    {
        $this->client->loginUser($this->john);
        $this->client->request('POST', '/logout');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();
    }

    public function testPostLogoutWithForgedTokenFromAnotherOriginDoesNotLogTheUserOut(): void
    {
        $this->client->loginUser($this->john);
        $this->client->request('GET', '/');

        // Simulate a cross-site POST (the classic logout-CSRF attack). The
        // forged value is long enough to pass the 24-character minimum, so
        // rejection comes from the origin / double-submit checks, not length.
        $this->client->request(
            'POST',
            '/logout',
            ['_csrf_token' => 'forged-csrf-token-value-xxxxxx'],
            [],
            [
                'HTTP_ORIGIN' => 'https://evil.example',
                'HTTP_REFERER' => 'https://evil.example/attack',
            ],
        );
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();
    }

    public function testPostLogoutWithValidTokenLogsTheUserOut(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        // KernelBrowser sets HTTP_REFERER to this page, which is same-origin,
        // so SameOriginCsrfTokenManager accepts the placeholder token from
        // csrf_token('logout') the same way a same-site form submit would
        // when Origin / Sec-Fetch-Site are present in a real browser.
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());
        $this->assertResponseRedirects('/');

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Logged in as', $crawler->text());
        $this->assertSelectorNotExists('form[action="/logout"]');

        $this->client->request('GET', '/reservations');
        $this->assertResponseRedirects('/login');
    }

    public function testGetLogoutWithTokenAndSameOriginWorksLikeEasyAdminSignOut(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/category');
        $this->assertResponseIsSuccessful();

        $signOut = $crawler->filter('a[href*="/logout"]');
        $this->assertGreaterThan(0, $signOut->count(), 'EasyAdmin user menu should render a Sign out link.');
        $href = (string) $signOut->attr('href');
        $this->assertStringContainsString('_csrf_token=', $href);

        // Clicking the EasyAdmin GET link sends a same-origin Referer.
        // LogoutListener accepts GET when the CSRF token is present; we
        // keep GET allowed for this reason rather than restricting logout
        // to POST (which would break the default EasyAdmin user menu).
        $this->client->request('GET', $href);
        $this->assertResponseRedirects('/');

        $this->client->request('GET', '/admin');
        $this->assertResponseRedirects('/login');
    }

    private function makeUser(
        UserPasswordHasherInterface $hasher,
        string $email,
        string $firstName,
        string $lastName,
        array $roles = [],
    ): User {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setIsVerified(true)
            ->setRoles($roles);

        return $user->setPassword($hasher->hashPassword($user, 'Hypegate#Test2026!'));
    }
}