<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Functional tests for login, CSRF protection, generic error messages,
 * login throttling, unverified-user behaviour and logout.
 */
class SecurityControllerTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $jane;
    private User $unverifiedBob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        // Reset login throttling / rate-limiter storage so each test starts clean.
        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $hasher = $container->get(UserPasswordHasherInterface::class);

        $this->john = $this->makeUser($hasher, 'john.doe@example.com', 'John', 'Doe', true);
        $this->jane = $this->makeUser($hasher, 'jane.doe@example.com', 'Jane', 'Doe', true);
        $this->unverifiedBob = $this->makeUser($hasher, 'bob.martin@example.com', 'Bob', 'Martin', false);

        $this->em->persist($this->john);
        $this->em->persist($this->jane);
        $this->em->persist($this->unverifiedBob);
        $this->em->flush();
    }

    public function testLoginPageRendersFormWithCsrfToken(): void
    {
        $crawler = $this->client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form input[name="_username"]');
        $this->assertSelectorExists('form input[name="_password"]');
        $token = $crawler->filter('form input[name="_csrf_token"]')->attr('value');
        $this->assertNotEmpty($token);
        $this->assertSelectorExists('form button[type="submit"]');
    }

    public function testValidLoginRedirectsAndAuthenticatesUser(): void
    {
        $this->submitLoginForm('john.doe@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/');
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Logged in as john.doe@example.com', $crawler->text());

        // Visiting /login while already authenticated redirects home.
        $this->client->request('GET', '/login');
        $this->assertResponseRedirects('/');
    }

    public function testWrongPasswordAndUnknownEmailReturnSameGenericError(): void
    {
        $this->submitLoginForm('john.doe@example.com', 'WrongPassword#123!');
        $this->assertResponseRedirects('/login');
        $wrongPasswordCrawler = $this->client->followRedirect();
        $wrongPasswordMessage = trim($wrongPasswordCrawler->filter('.alert-danger')->text());

        $this->submitLoginForm('unknown.person@example.com', 'WrongPassword#123!');
        $this->assertResponseRedirects('/login');
        $unknownEmailCrawler = $this->client->followRedirect();
        $unknownEmailMessage = trim($unknownEmailCrawler->filter('.alert-danger')->text());

        $this->assertSame('Invalid credentials.', $wrongPasswordMessage);
        $this->assertSame($wrongPasswordMessage, $unknownEmailMessage);

        // Caller remains unauthenticated.
        $this->client->request('GET', '/cart');
        $this->assertResponseRedirects('/login');
    }

    public function testLoginWithInvalidOrMissingCsrfTokenIsRejected(): void
    {
        $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_username' => 'john.doe@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => 'forged-csrf-token',
        ]);

        $this->assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'Invalid CSRF token.');

        $this->client->request('POST', '/login', [
            '_username' => 'john.doe@example.com',
            '_password' => self::PASSWORD,
        ]);

        $this->assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'Invalid CSRF token.');

        $this->client->request('GET', '/cart');
        $this->assertResponseRedirects('/login');
    }

    public function testUnverifiedUserCanLogInAndSeesVerificationReminder(): void
    {
        $this->submitLoginForm('bob.martin@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/');
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Logged in as bob.martin@example.com', $crawler->text());
        $this->assertStringContainsString('Your email is not verified yet.', $crawler->text());
    }

    public function testLoginThrottlingBlocksAfterFiveFailedAttempts(): void
    {
        // Configured in security.yaml: max_attempts: 5, interval: '15 minutes'.
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->submitLoginForm('john.doe@example.com', 'WrongPassword#'.$attempt.'!');
            $this->assertResponseRedirects('/login');
            $crawler = $this->client->followRedirect();
            $this->assertSelectorTextContains('.alert-danger', 'Invalid credentials.');
        }

        // 6th attempt must be blocked even when using the right password.
        $this->submitLoginForm('john.doe@example.com', self::PASSWORD);
        $this->assertResponseRedirects('/login');
        $throttledCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('Too many failed login attempts', $throttledCrawler->filter('.alert-danger')->text());

        // Local throttling is keyed by username + IP, so another account can still sign in.
        $this->submitLoginForm('jane.doe@example.com', self::PASSWORD);
        $this->assertResponseRedirects('/');
        $janeCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('Logged in as jane.doe@example.com', $janeCrawler->text());

        // Log Jane out and confirm John remains unauthenticated and throttled.
        $this->logoutViaForm();
        $this->client->request('GET', '/cart');
        $this->assertResponseRedirects('/login');
    }

    public function testLogoutClearsAuthentication(): void
    {
        $this->submitLoginForm('john.doe@example.com', self::PASSWORD);
        $this->assertResponseRedirects('/');
        $this->client->followRedirect();

        $this->logoutViaForm();
        $this->assertResponseRedirects('/');

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Logged in as', $crawler->text());

        $this->client->request('GET', '/cart');
        $this->assertResponseRedirects('/login');
    }

    private function submitLoginForm(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('form input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            '_username' => $email,
            '_password' => $password,
            '_csrf_token' => $token,
        ]);
    }

    private function logoutViaForm(): void
    {
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());
    }

    private function makeUser(
        UserPasswordHasherInterface $hasher,
        string $email,
        string $firstName,
        string $lastName,
        bool $verified,
    ): User {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setIsVerified($verified);

        return $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
    }
}