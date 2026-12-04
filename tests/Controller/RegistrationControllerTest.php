<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Functional tests for RegistrationController: sign up (success, validation
 * errors, duplicate email), the email verification link (valid, tampered,
 * wrong user, anonymous) and the resend action.
 * The look of the emails is covered by BrandedEmailTest.
 */
class RegistrationControllerTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private UserPasswordHasherInterface $hasher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);

        // Reset the verification-resend rate limiter so each test starts clean.
        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
    }

    public function testRegisterPageRendersForm(): void
    {
        $this->client->request('GET', '/register');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Create your account');
        foreach (['firstName', 'lastName', 'email', 'phone', 'plainPassword_first', 'plainPassword_second', 'agreeTerms'] as $field) {
            $this->assertSelectorExists('#registration_form_'.$field);
        }
        $this->assertSelectorExists('form[data-controller="password-visibility"][novalidate]');
    }

    public function testLoggedInUserIsRedirectedAwayFromRegister(): void
    {
        $this->client->loginUser($this->persistUser('john.doe@example.com', 'John', 'Doe', true));

        $this->client->request('GET', '/register');
        $this->assertResponseRedirects('/');
    }

    public function testSuccessfulRegistrationCreatesUnverifiedUserAndSendsConfirmationEmail(): void
    {
        $this->submitRegistration('new.user@example.com');

        $this->assertResponseRedirects('/login');
        // Mailer assertions look at the last request only: check before following the redirect.
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'To', 'new.user@example.com');
        $this->assertEmailAddressContains($email, 'From', 'no-reply@hypegate.local');
        $this->assertEmailTextBodyContains($email, '/verify/email');

        $this->assertStringContainsString(
            'Your account was created. Check your inbox and click the link to confirm your email, it will sign you in.',
            $this->client->followRedirect()->filter('.alert-success')->text(),
        );

        $user = $this->findUser('new.user@example.com');
        $this->assertNotNull($user);
        $this->assertSame('Nadia', $user->getFirstName());
        $this->assertSame('Ben Ali', $user->getLastName());
        $this->assertSame('+216 20 123 456', $user->getPhone());
        $this->assertFalse($user->isVerified());
        $this->assertTrue($user->isEnabled());
        $this->assertSame(['ROLE_USER'], $user->getRoles());
        $this->assertNotNull($user->getCreatedAt());
        $this->assertNotSame(self::PASSWORD, $user->getPassword());
        $this->assertTrue($this->hasher->isPasswordValid($user, self::PASSWORD));
    }

    public function testRegistrationValidationErrorsCreateNoUserAndSendNoEmail(): void
    {
        $crawler = $this->client->request('GET', '/register');
        $form = $crawler->selectButton('Create account')->form();
        $form['registration_form[firstName]'] = '';
        $form['registration_form[lastName]'] = '';
        $form['registration_form[email]'] = 'not-an-email';
        $form['registration_form[phone]'] = 'abc';
        $form['registration_form[plainPassword][first]'] = 'short';
        $form['registration_form[plainPassword][second]'] = 'different';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $text = $result->text();
        $this->assertStringContainsString('This value should not be blank.', $text);
        $this->assertStringContainsString('This value is not a valid email address.', $text);
        $this->assertStringContainsString('Enter a valid phone number.', $text);
        $this->assertStringContainsString('The passwords do not match.', $text);
        $this->assertStringContainsString('You should agree to our terms.', $text);

        $this->assertSame(0, $this->em->getRepository(User::class)->count([]));
        $this->assertEmailCount(0);
    }

    public function testWeakPasswordIsRejected(): void
    {
        $result = $this->submitRegistration('weak@example.com', 'aaaaaaaaaaaaaaaa');

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('The password strength is too low.', $result->text());
        $this->assertNull($this->findUser('weak@example.com'));
        $this->assertEmailCount(0);
    }

    public function testRegisteringWithAnExistingEmailIsRejected(): void
    {
        $this->persistUser('john.doe@example.com', 'John', 'Doe', true);

        $result = $this->submitRegistration('john.doe@example.com');

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('An account with this email already exists.', $result->text());
        $this->assertSame(1, $this->em->getRepository(User::class)->count([]));
        $this->assertEmailCount(0);
    }

    public function testButtonInTheHtmlEmailVerifiesAndSignsTheNewUserIn(): void
    {
        $this->submitRegistration('new.user@example.com');
        $this->assertEmailCount(1);
        // The href exactly as a mail client sees it (entities decoded once by the HTML parser).
        $link = $this->buttonLinkFrom($this->getMailerMessage());
        $this->assertStringNotContainsString('&amp;', $link, 'The query string is not double-escaped.');
        $this->assertStringContainsString('id=', $link);

        // A fresh, anonymous browser: the user just clicks the button in their inbox.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);

        $this->assertResponseRedirects('/');
        $home = $this->client->followRedirect();
        $this->assertStringContainsString('Your email address has been verified. Welcome to Hypegate!', $home->filter('.alert-success')->text());
        $this->assertStringContainsString('Logged in as new.user@example.com', $home->text());
        $this->assertTrue($this->findUser('new.user@example.com')->isVerified());

        // Really signed in: a ROLE_USER page opens.
        $this->client->request('GET', '/profile');
        $this->assertResponseIsSuccessful();
    }

    public function testTextLinkVerifiesTheSignedInUserAndKeepsTheSession(): void
    {
        $this->submitRegistration('new.user@example.com');
        $link = $this->verificationLinkFrom($this->getMailerMessage());

        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->findUser('new.user@example.com'));
        $this->client->request('GET', $link);

        $this->assertResponseRedirects('/');
        $this->assertStringContainsString('Your email address has been verified.', $this->client->followRedirect()->filter('.alert-success')->text());
        $this->assertTrue($this->findUser('new.user@example.com')->isVerified());
    }

    public function testUsingTheLinkAgainDoesNotSignInASecondTime(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $link = $this->requestVerificationLink($bob);

        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/');

        // Same link, new anonymous browser: still valid, but it is not a login link.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/login');
        $this->assertStringContainsString('Your email address has been verified. Please sign in.', $this->client->followRedirect()->filter('.alert-success')->text());
        $this->client->request('GET', '/profile');
        $this->assertResponseRedirects('/login');
    }

    public function testDisabledUserIsVerifiedButNotSignedIn(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $link = $this->requestVerificationLink($bob);
        $this->em->getRepository(User::class)->find($bob->getId())->setEnabled(false);
        $this->em->flush();

        $this->client->request('GET', $link);

        $this->assertResponseRedirects('/login');
        $this->assertTrue($this->findUser('bob.martin@example.com')->isVerified());
        $this->client->request('GET', '/profile');
        $this->assertResponseRedirects('/login');
    }

    public function testLinkWithAnUnknownOrSwappedIdIsRejected(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $carol = $this->persistUser('carol.smith@example.com', 'Carol', 'Smith', false);
        $link = $this->requestVerificationLink($bob);

        foreach (['999999', (string) $carol->getId()] as $id) {
            $this->client->getCookieJar()->clear();
            $this->client->request('GET', preg_replace('/([?&])id=\d+/', '${1}id='.$id, $link));

            $this->assertResponseRedirects('/login', null, 'id='.$id);
            $this->assertCount(1, $this->client->followRedirect()->filter('.flash-verify_email_error.alert-danger'));
            $this->client->request('GET', '/profile');
            $this->assertResponseRedirects('/login');
        }

        $this->assertFalse($this->findUser('bob.martin@example.com')->isVerified());
        $this->assertFalse($this->findUser('carol.smith@example.com')->isVerified());
    }

    public function testTamperedVerificationLinkIsRejectedWithDangerFlash(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $link = $this->requestVerificationLink($bob);

        $this->client->loginUser($bob);
        $this->client->request('GET', preg_replace('/signature=[^&]+/', 'signature=forged', $link));

        $this->assertResponseRedirects('/');
        $crawler = $this->client->followRedirect();
        $this->assertCount(1, $crawler->filter('.flash-verify_email_error.alert-danger'));
        $this->assertFalse($this->findUser('bob.martin@example.com')->isVerified());
    }

    public function testLinkOpenedWhileSignedInAsSomeoneElseVerifiesTheOwnerButKeepsTheSession(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $carol = $this->persistUser('carol.smith@example.com', 'Carol', 'Smith', false);
        $bobsLink = $this->requestVerificationLink($bob);

        $this->client->loginUser($carol);
        $this->client->request('GET', $bobsLink);

        $this->assertResponseRedirects('/');
        $home = $this->client->followRedirect();
        $this->assertStringContainsString('You are still signed in as carol.smith@example.com.', $home->filter('.alert-success')->text());
        $this->assertStringContainsString('Logged in as carol.smith@example.com', $home->text());
        // The link proves Bob owns his inbox; Carol is not touched.
        $this->assertTrue($this->findUser('bob.martin@example.com')->isVerified());
        $this->assertFalse($this->findUser('carol.smith@example.com')->isVerified());
    }

    public function testResendRequiresLoginPostAndValidCsrf(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);

        $this->client->request('POST', '/verify/resend', ['_token' => 'x']);
        $this->assertResponseRedirects('/login');

        $this->client->loginUser($bob);
        $this->client->request('GET', '/verify/resend');
        $this->assertResponseStatusCodeSame(405);

        $this->client->request('POST', '/verify/resend', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/verify/resend');
        $this->assertResponseStatusCodeSame(403);

        $this->assertEmailCount(0);
    }

    public function testResendForAlreadyVerifiedUserSendsNothing(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $this->client->loginUser($bob);
        // Only unverified users see the resend form, so read the token first.
        $token = $this->resendToken();

        $this->em->getRepository(User::class)->find($bob->getId())->setIsVerified(true);
        $this->em->flush();

        $this->client->request('POST', '/verify/resend', ['_token' => $token]);

        $this->assertResponseRedirects('/');
        $this->assertEmailCount(0);
        $this->assertStringContainsString('Your email is already verified.', $this->client->followRedirect()->filter('.alert-info')->text());
    }

    public function testResendIsRateLimitedAfterThreeEmails(): void
    {
        $bob = $this->persistUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $this->client->loginUser($bob);
        $token = $this->resendToken();

        for ($i = 1; $i <= 3; ++$i) {
            $this->client->request('POST', '/verify/resend', ['_token' => $token]);
            $this->assertResponseRedirects('/');
            $this->assertEmailCount(1);
            $this->assertStringContainsString('A new verification email has been sent.', $this->client->followRedirect()->filter('.alert-success')->text());
        }

        $this->client->request('POST', '/verify/resend', ['_token' => $token]);
        $this->assertResponseRedirects('/');
        $this->assertEmailCount(0);
        $this->assertStringContainsString('Too many verification emails requested.', $this->client->followRedirect()->filter('.alert-warning')->text());
    }

    private function submitRegistration(string $email, string $password = self::PASSWORD): Crawler
    {
        $crawler = $this->client->request('GET', '/register');
        $form = $crawler->selectButton('Create account')->form();
        $form['registration_form[firstName]'] = 'Nadia';
        $form['registration_form[lastName]'] = 'Ben Ali';
        $form['registration_form[email]'] = $email;
        $form['registration_form[phone]'] = '+216 20 123 456';
        $form['registration_form[plainPassword][first]'] = $password;
        $form['registration_form[plainPassword][second]'] = $password;
        $form['registration_form[agreeTerms]']->tick();

        return $this->client->submit($form);
    }

    /**
     * Sends a verification email for $user through the resend action and
     * returns the signed link from it.
     */
    private function requestVerificationLink(User $user): string
    {
        $this->client->loginUser($user);
        $this->client->request('POST', '/verify/resend', ['_token' => $this->resendToken()]);
        $this->assertResponseRedirects('/');
        $this->assertEmailCount(1);
        $link = $this->verificationLinkFrom($this->getMailerMessage());

        // Back to an anonymous browser: the test decides who opens the link.
        $this->client->getCookieJar()->clear();

        return $link;
    }

    private function resendToken(): string
    {
        $crawler = $this->client->request('GET', '/profile');
        $node = $crawler->filter('form[action="/verify/resend"] input[name="_token"]');
        $this->assertCount(1, $node, 'The resend form is shown to unverified users.');

        return (string) $node->attr('value');
    }

    private function verificationLinkFrom(?RawMessage $message): string
    {
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame(1, preg_match('#https?://\S+/verify/email\?\S+#', (string) $message->getTextBody(), $matches));

        return html_entity_decode($matches[0]);
    }

    /**
     * The "Confirm my email" button href, parsed from the HTML body like a mail client does.
     */
    private function buttonLinkFrom(?RawMessage $message): string
    {
        $this->assertInstanceOf(Email::class, $message);
        $button = (new Crawler((string) $message->getHtmlBody()))->filterXPath('//a[contains(normalize-space(.), "Confirm my email")]');
        $this->assertCount(1, $button);

        return (string) $button->attr('href');
    }

    private function persistUser(string $email, string $firstName, string $lastName, bool $verified): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setIsVerified($verified);
        $user->setPassword($this->hasher->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function findUser(string $email): ?User
    {
        $this->em->clear();

        return $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
    }
}
