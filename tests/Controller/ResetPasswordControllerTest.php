<?php

namespace App\Tests\Controller;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Functional tests for ResetPasswordController: the request page, a full reset
 * with a valid token, and the failure paths.
 * The email content is covered by BrandedEmailTest and the invalid-token flash
 * by ErrorPagesTest.
 */
class ResetPasswordControllerTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';
    private const string NEW_PASSWORD = 'Brand#NewPass2026!Zq';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private UserPasswordHasherInterface $hasher;
    private User $john;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);

        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setIsVerified(true);
        $this->john->setPassword($this->hasher->hashPassword($this->john, self::PASSWORD));
        $this->em->persist($this->john);
        $this->em->flush();
    }

    public function testRequestPageRendersTheBrandedForm(): void
    {
        $this->client->request('GET', '/reset-password');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Reset your password');
        $this->assertSelectorExists('.hg-auth form[novalidate] input[name="reset_password_request_form[email]"]');
        $this->assertSelectorExists('a[href="/login"]');
    }

    public function testLoggedInUserIsRedirectedAwayFromTheRequestPage(): void
    {
        $this->client->loginUser($this->john);

        $this->client->request('GET', '/reset-password');
        $this->assertResponseRedirects('/');
    }

    public function testInvalidEmailStaysOnTheFormAndSendsNothing(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $result = $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => 'not-an-email',
        ]));

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('This value is not a valid email address.', $result->text());
        $this->assertEmailCount(0);
        $this->assertSame(0, $this->em->getRepository(ResetPasswordRequest::class)->count([]));
    }

    public function testAnotherRequestRightAfterTheFirstIsThrottledButLooksTheSame(): void
    {
        $this->requestResetEmailFor('john.doe@example.com');
        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(1);

        // throttle_limit is one hour: no second email, same generic answer.
        $this->requestResetEmailFor('john.doe@example.com');
        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(0);
        $this->assertSame(1, $this->em->getRepository(ResetPasswordRequest::class)->count([]));
    }

    public function testResetWithValidTokenChangesThePasswordOnce(): void
    {
        $token = $this->generateToken();

        // The token is moved from the URL to the session, then the form is shown.
        $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->assertResponseRedirects('/reset-password/reset');
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.hg-auth form[data-controller="password-visibility"]');

        $this->client->submit($crawler->selectButton('Reset password')->form([
            'reset_password_form[plainPassword][first]' => self::NEW_PASSWORD,
            'reset_password_form[plainPassword][second]' => self::NEW_PASSWORD,
        ]));

        $this->assertResponseRedirects('/login');
        $this->assertStringContainsString('Your password has been reset. You can now log in.', $this->client->followRedirect()->filter('.alert-success')->text());

        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertTrue($this->hasher->isPasswordValid($saved, self::NEW_PASSWORD));
        $this->assertFalse($this->hasher->isPasswordValid($saved, self::PASSWORD));
        // A token is single-use: the request row is removed.
        $this->assertSame(0, $this->em->getRepository(ResetPasswordRequest::class)->count([]));

        // The new password works at the login form.
        $login = $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_username' => 'john.doe@example.com',
            '_password' => self::NEW_PASSWORD,
            '_csrf_token' => $login->filter('form input[name="_csrf_token"]')->attr('value'),
        ]);
        $this->assertResponseRedirects('/');

        // Using the same link again fails.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->client->followRedirect();
        $this->assertResponseRedirects('/reset-password');
        $this->assertCount(1, $this->client->followRedirect()->filter('.flash-reset_password_error.alert-danger'));
    }

    public function testResetFormRejectsMismatchWeakAndBlankPasswords(): void
    {
        $token = $this->generateToken();
        $this->client->request('GET', '/reset-password/reset/'.$token);

        $cases = [
            'The passwords do not match.' => [self::NEW_PASSWORD, 'Another#Pass2026!Zq'],
            'This value is too short.' => ['Sh0rt#pw', 'Sh0rt#pw'],
            'The password strength is too low.' => ['aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaa'],
            'This value should not be blank.' => ['', ''],
        ];

        foreach ($cases as $expected => [$first, $second]) {
            $crawler = $this->client->request('GET', '/reset-password/reset');
            $result = $this->client->submit($crawler->selectButton('Reset password')->form([
                'reset_password_form[plainPassword][first]' => $first,
                'reset_password_form[plainPassword][second]' => $second,
            ]));

            $this->assertResponseStatusCodeSame(422, $expected);
            $this->assertStringContainsString($expected, $result->text());
        }

        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertTrue($this->hasher->isPasswordValid($saved, self::PASSWORD));
        // The token was not used up by the failed attempts.
        $this->assertSame(1, $this->em->getRepository(ResetPasswordRequest::class)->count([]));
    }

    public function testResetPageWithoutATokenIsNotFound(): void
    {
        $this->client->request('GET', '/reset-password/reset');

        $this->assertResponseStatusCodeSame(404);
    }

    private function requestResetEmailFor(string $email): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => $email,
        ]));
    }

    private function generateToken(): string
    {
        $helper = static::getContainer()->get(ResetPasswordHelperInterface::class);

        return $helper->generateResetToken($this->em->getRepository(User::class)->find($this->john->getId()))->getToken();
    }
}
