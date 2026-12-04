<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The "registration" rate limiter: at most 5 new accounts per IP per hour
 * (sliding window). Only successful sign-ups count.
 */
class RegistrationRateLimitTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        // Rate limiter state lives in the cache pool: start every test clean.
        $container->get('cache.rate_limiter')->clear();

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
    }

    protected function tearDown(): void
    {
        // Do not leave a full limiter behind for the next test class.
        static::getContainer()->get('cache.rate_limiter')->clear();
        parent::tearDown();
    }

    public function testSixthAccountFromTheSameIpWithinAnHourIsRefused(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->submitRegistration(sprintf('user%d@example.com', $i));
            $this->assertResponseRedirects('/login', null, 'Sign-up #'.$i);
            $this->assertEmailCount(1);
        }

        $result = $this->submitRegistration('user6@example.com');

        $this->assertResponseStatusCodeSame(429);
        $this->assertStringContainsString(
            'Too many accounts were created from your network. Please try again later.',
            $result->filter('.alert-warning')->text(),
        );
        // The form is shown again with what was typed.
        $this->assertSame('user6@example.com', $result->filter('#registration_form_email')->attr('value'));
        $this->assertEmailCount(0);
        $this->assertNull($this->findUser('user6@example.com'));
        $this->assertSame(5, $this->em->getRepository(User::class)->count([]));
    }

    public function testValidationErrorsDoNotUseTheLimit(): void
    {
        for ($i = 1; $i <= 6; ++$i) {
            $this->submitRegistration('not-an-email');
            $this->assertResponseStatusCodeSame(422);
        }

        $this->submitRegistration('real.user@example.com');
        $this->assertResponseRedirects('/login');
        $this->assertNotNull($this->findUser('real.user@example.com'));
    }

    public function testTheLimitIsPerIpAddress(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->submitRegistration(sprintf('user%d@example.com', $i));
        }
        $this->submitRegistration('user6@example.com');
        $this->assertResponseStatusCodeSame(429);

        // Another visitor (another IP) can still sign up.
        $this->submitRegistration('neighbour@example.com', '203.0.113.7');
        $this->assertResponseRedirects('/login');
        $this->assertNotNull($this->findUser('neighbour@example.com'));
    }

    public function testRegisterPageStillOpensWhenTheLimitIsReached(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->submitRegistration(sprintf('user%d@example.com', $i));
        }

        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.alert-warning');
    }

    private function submitRegistration(string $email, string $ip = '127.0.0.1'): Crawler
    {
        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('REMOTE_ADDR', $ip);
        $crawler = $this->client->request('GET', '/register');
        $form = $crawler->selectButton('Create account')->form();
        $form['registration_form[firstName]'] = 'Nadia';
        $form['registration_form[lastName]'] = 'Ben Ali';
        $form['registration_form[email]'] = $email;
        $form['registration_form[phone]'] = '+216 20 123 456';
        $form['registration_form[plainPassword][first]'] = self::PASSWORD;
        $form['registration_form[plainPassword][second]'] = self::PASSWORD;
        $form['registration_form[agreeTerms]']->tick();

        return $this->client->submit($form);
    }

    private function findUser(string $email): ?User
    {
        $this->em->clear();

        return $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
    }
}
