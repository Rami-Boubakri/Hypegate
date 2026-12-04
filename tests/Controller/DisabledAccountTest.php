<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A disabled customer (User::$enabled = false) cannot log in, and a customer
 * disabled while logged in is signed out on the next request
 * (EnabledUserChecker + DisabledCustomerSessionSubscriber).
 */
class DisabledAccountTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $disabledDana;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = $this->makeUser($hasher, 'john.doe@example.com', 'John', 'Doe', true);
        $this->disabledDana = $this->makeUser($hasher, 'dana.khelifi@example.com', 'Dana', 'Khelifi', false);
        $this->em->persist($this->john);
        $this->em->persist($this->disabledDana);
        $this->em->flush();
    }

    public function testDisabledUserCannotLogInEvenWithTheCorrectPassword(): void
    {
        $this->submitLoginForm('dana.khelifi@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();
        $this->assertSelectorExists('.alert-danger');
        $this->assertStringNotContainsString('Logged in as', $crawler->text());

        // Still anonymous.
        $this->client->request('GET', '/profile');
        $this->assertResponseRedirects('/login');
    }

    public function testEnabledUserStillLogsInNormally(): void
    {
        $this->submitLoginForm('john.doe@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/');
        $this->assertStringContainsString('Logged in as john.doe@example.com', $this->client->followRedirect()->text());
    }

    public function testUserDisabledWhileLoggedInIsSignedOutOnTheNextRequest(): void
    {
        $this->submitLoginForm('john.doe@example.com', self::PASSWORD);
        $this->client->followRedirect();
        $this->client->request('GET', '/profile');
        $this->assertResponseIsSuccessful();

        // An admin disables the account (what CustomerStatusController does).
        $this->em->clear();
        $this->em->getRepository(User::class)->find($this->john->getId())->setEnabled(false);
        $this->em->flush();

        $this->client->request('GET', '/profile');
        $this->assertResponseRedirects('/login');

        // The session was invalidated: the user is anonymous, not just redirected once.
        $this->client->request('GET', '/profile');
        $this->assertResponseRedirects('/login');
        $this->client->request('GET', '/');
        $this->assertStringNotContainsString('Logged in as', $this->client->getCrawler()->text());
    }

    public function testDisabledUserIsSignedOutOnPublicPagesToo(): void
    {
        $this->client->loginUser($this->john);
        $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $this->em->getRepository(User::class)->find($this->john->getId())->setEnabled(false);
        $this->em->flush();

        $this->client->request('GET', '/events');
        $this->assertResponseRedirects('/login');
    }

    public function testReEnabledUserCanLogInAgain(): void
    {
        $this->em->getRepository(User::class)->find($this->disabledDana->getId())->setEnabled(true);
        $this->em->flush();

        $this->submitLoginForm('dana.khelifi@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/');
        $this->assertStringContainsString('Logged in as dana.khelifi@example.com', $this->client->followRedirect()->text());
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

    private function makeUser(UserPasswordHasherInterface $hasher, string $email, string $firstName, string $lastName, bool $enabled): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setEnabled($enabled)
            ->setIsVerified(true);

        return $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
    }
}
