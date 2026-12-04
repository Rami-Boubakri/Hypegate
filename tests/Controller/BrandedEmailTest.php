<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;

/**
 * Confirmation and password-reset emails use the branded layout,
 * include a CTA and a plain-text fallback, and are not sent to unknown addresses.
 */
class BrandedEmailTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $verifiedJohn;
    private User $unverifiedBob;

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

        $this->verifiedJohn = $this->makeUser('john.doe@example.com', 'John', 'Doe', true);
        $this->unverifiedBob = $this->makeUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $this->em->persist($this->verifiedJohn);
        $this->em->persist($this->unverifiedBob);
        $this->em->flush();
    }

    public function testResendVerificationSendsBrandedConfirmationEmail(): void
    {
        $this->client->loginUser($this->unverifiedBob);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Resend verification email')->form());
        $this->assertResponseRedirects();
        $this->assertEmailCount(1);

        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'From', 'no-reply@hypegate.local');
        $this->assertEmailAddressContains($email, 'To', 'bob.martin@example.com');
        $this->assertEmailHeaderSame($email, 'Subject', 'Confirm your email — Hypegate');

        $this->assertEmailHtmlBodyContains($email, 'Hypegate');
        $this->assertEmailHtmlBodyContains($email, 'Hi Bob,');
        $this->assertEmailHtmlBodyContains($email, 'Confirm my email');
        $this->assertEmailHtmlBodyContains($email, 'If the button does not work');
        $this->assertEmailHtmlBodyContains($email, '/verify/email');
        $this->assertEmailHtmlBodyContains($email, 'Student project, demo data only');
        $this->assertEmailHtmlBodyContains($email, '#5B3DF5');

        $this->assertEmailTextBodyContains($email, 'Hi Bob,');
        $this->assertEmailTextBodyContains($email, '/verify/email');
        $this->assertEmailTextBodyContains($email, 'Hypegate');
        $this->assertEmailTextBodyContains($email, 'expire');
    }

    public function testPasswordResetSendsBrandedEmail(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => 'john.doe@example.com',
        ]));
        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(1);

        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'From', 'no-reply@hypegate.local');
        $this->assertEmailAddressContains($email, 'To', 'john.doe@example.com');
        $this->assertEmailHeaderSame($email, 'Subject', 'Reset your password — Hypegate');

        $this->assertEmailHtmlBodyContains($email, 'Hypegate');
        $this->assertEmailHtmlBodyContains($email, 'Hi John,');
        $this->assertEmailHtmlBodyContains($email, 'Reset my password');
        $this->assertEmailHtmlBodyContains($email, 'If the button does not work');
        $this->assertEmailHtmlBodyContains($email, '/reset-password/reset/');
        $this->assertEmailHtmlBodyContains($email, 'Student project, demo data only');
        $this->assertEmailHtmlBodyContains($email, '#5B3DF5');

        $this->assertEmailTextBodyContains($email, 'Hi John,');
        $this->assertEmailTextBodyContains($email, '/reset-password/reset/');
        $this->assertEmailTextBodyContains($email, 'Hypegate');
        $this->assertEmailTextBodyContains($email, 'expire');
    }

    public function testConfirmButtonLinkFromTheHtmlEmailWorks(): void
    {
        $this->client->loginUser($this->unverifiedBob);
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Resend verification email')->form());
        $this->assertEmailCount(1);

        // Parse the HTML like a mail client: entities are decoded exactly once.
        [$button, $fallback] = $this->emailLinks($this->getMailerMessage(), 'Confirm my email');
        $this->assertSame($button, $fallback, 'Button and fallback link are the same URL.');
        $this->assertStringNotContainsString('&amp;', $button, 'No double-escaped "&amp;amp;" in the href.');
        foreach (['expires=', 'id=', 'signature=', 'token='] as $param) {
            $this->assertStringContainsString($param, $button);
        }

        // Clicked from the inbox in a fresh browser: verified and signed in.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $button);
        $this->assertResponseRedirects('/');
        $home = $this->client->followRedirect();
        $this->assertStringContainsString('Your email address has been verified.', $home->filter('.alert-success')->text());
        $this->assertStringContainsString('Logged in as bob.martin@example.com', $home->text());

        $this->em->clear();
        $this->assertTrue($this->em->getRepository(User::class)->find($this->unverifiedBob->getId())->isVerified());
    }

    public function testResetButtonLinkFromTheHtmlEmailWorks(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => 'john.doe@example.com',
        ]));
        $this->assertEmailCount(1);

        [$button, $fallback] = $this->emailLinks($this->getMailerMessage(), 'Reset my password');
        $this->assertSame($button, $fallback);
        $this->assertMatchesRegularExpression('#^https?://[^/]+/reset-password/reset/[A-Za-z0-9]+$#', $button);

        $this->client->request('GET', $button);
        $this->assertResponseRedirects('/reset-password/reset');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[name="reset_password_form[plainPassword][first]"]');
    }

    public function testPasswordResetForUnknownEmailSendsNothing(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => 'nobody@example.com',
        ]));

        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(0);
    }

    /**
     * @return array{string, string} the CTA button href and the fallback link href
     */
    private function emailLinks(mixed $message, string $buttonLabel): array
    {
        $this->assertInstanceOf(Email::class, $message);
        $html = new Crawler((string) $message->getHtmlBody());
        $button = $html->filterXPath(sprintf('//a[contains(normalize-space(.), "%s")]', $buttonLabel));
        $fallback = $html->filterXPath('//p[contains(., "If the button does not work")]/following-sibling::p[1]/a');
        $this->assertCount(1, $button);
        $this->assertCount(1, $fallback);

        return [(string) $button->attr('href'), (string) $fallback->attr('href')];
    }

    private function makeUser(string $email, string $firstName, string $lastName, bool $verified): User
    {
        return (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPassword('not-a-real-hash')
            ->setIsVerified($verified);
    }
}
