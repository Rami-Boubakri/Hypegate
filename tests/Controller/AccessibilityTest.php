<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Small accessibility checks on the shared layout.
 */
class AccessibilityTest extends WebTestCase
{
    private KernelBrowser $client;
    private User $john;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setIsVerified(true);
        $em->persist($this->john);
        $em->flush();
    }

    public function testMyTicketsLinkIsMarkedAsCurrentPageOnlyOnTicketPages(): void
    {
        $this->client->loginUser($this->john);

        $crawler = $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();
        $link = $crawler->filter('a.nav-link[data-tour="tickets"]');
        $this->assertSame('page', $link->attr('aria-current'));
        $this->assertStringContainsString('active', (string) $link->attr('class'));
        $this->assertCount(1, $crawler->filter('.navbar a.nav-link[aria-current="page"]'));

        $home = $this->client->request('GET', '/');
        $this->assertNull($home->filter('a.nav-link[data-tour="tickets"]')->attr('aria-current'));
        $this->assertSame('page', $home->filter('.navbar a.nav-link[aria-current="page"]')->attr('aria-current'));
        $this->assertStringContainsString('Home', $home->filter('.navbar a.nav-link[aria-current="page"]')->text());
    }

    public function testTourButtonHasAnAccessibleName(): void
    {
        $crawler = $this->client->request('GET', '/');

        $button = $crawler->filter('nav button[data-action="tour#start"]');
        $this->assertCount(1, $button);
        $this->assertSame('Start the interactive tour', $button->attr('aria-label'));
        // The decorative emoji is hidden from screen readers.
        $this->assertCount(1, $button->filter('span[aria-hidden="true"]'));
    }

    public function testIconOnlyButtonsInTheLayoutHaveLabels(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertSame('Toggle navigation', $crawler->filter('button.navbar-toggler')->attr('aria-label'));
        $this->assertNotEmpty($crawler->filter('button.hg-theme-switch')->attr('aria-label'));
    }

    public function testRemovedDemoFilesAreGone(): void
    {
        $root = static::getContainer()->getParameter('kernel.project_dir');

        $this->assertFileDoesNotExist($root.'/assets/controllers/hello_controller.js');
        $this->assertFileDoesNotExist($root.'/templates/security/_logout_form.html.twig');
    }
}
