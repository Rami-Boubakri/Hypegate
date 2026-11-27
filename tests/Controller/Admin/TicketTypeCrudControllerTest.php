<?php

namespace App\Tests\Controller\Admin;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * EasyAdmin TicketTypeCrudController: the price is typed in TND (25.500)
 * and stored in millimes (25500); the venue capacity rule still applies.
 */
class TicketTypeCrudControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private Event $concert;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->admin = (new User())
            ->setEmail('admin@example.com')
            ->setFirstName('Jane')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setRoles(['ROLE_ADMIN'])
            ->setIsVerified(true);
        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
        $start = new \DateTimeImmutable('+10 days');
        $this->concert = (new Event())
            ->setTitle('Tunis Jazz Night')
            ->setSlug('tunis-jazz-night')
            ->setDescription('A test event.')
            ->setPrice(25000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);

        foreach ([$this->admin, $category, $venue, $this->concert] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testPriceIsTypedInTndAndStoredInMillimes(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/ticket-type/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $form['TicketType[name]'] = 'VIP';
        $form['TicketType[quantity]'] = '20';
        $form['TicketType[price]'] = '25.500';
        $form['TicketType[event]'] = (string) $this->concert->getId();
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $ticketType = $this->em->getRepository(TicketType::class)->findOneBy(['name' => 'VIP']);
        $this->assertNotNull($ticketType);
        $this->assertSame(25500, $ticketType->getPrice());
        $this->assertSame(0, $ticketType->getSold());

        // The edit form shows the price back in TND with 3 decimals.
        $edit = $this->client->request('GET', '/admin/ticket-type/'.$ticketType->getId().'/edit');
        $this->assertSame('25.500', $edit->filter('#TicketType_price')->attr('value'));

        // The list shows it as a TND amount.
        $index = $this->client->request('GET', '/admin/ticket-type');
        $this->assertStringContainsString('25.500', $index->text());
    }

    public function testFreeTicketAndNegativePrice(): void
    {
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/admin/ticket-type/new');
        $form = $crawler->selectButton('Create')->form();
        $form['TicketType[name]'] = 'Bad price';
        $form['TicketType[quantity]'] = '10';
        $form['TicketType[price]'] = '-1';
        $form['TicketType[event]'] = (string) $this->concert->getId();
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);

        $crawler = $this->client->request('GET', '/admin/ticket-type/new');
        $form = $crawler->selectButton('Create')->form();
        $form['TicketType[name]'] = 'Free pass';
        $form['TicketType[quantity]'] = '10';
        $form['TicketType[price]'] = '0';
        $form['TicketType[event]'] = (string) $this->concert->getId();
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $this->assertNull($this->em->getRepository(TicketType::class)->findOneBy(['name' => 'Bad price']));
        $this->assertSame(0, $this->em->getRepository(TicketType::class)->findOneBy(['name' => 'Free pass'])->getPrice());
    }

    public function testTotalQuantityCannotExceedVenueCapacity(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/ticket-type/new');

        $form = $crawler->selectButton('Create')->form();
        $form['TicketType[name]'] = 'Standard';
        $form['TicketType[quantity]'] = '101';
        $form['TicketType[price]'] = '25.000';
        $form['TicketType[event]'] = (string) $this->concert->getId();
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('The total ticket quantity cannot exceed the venue capacity.', $result->text());
        $this->assertSame(0, $this->em->getRepository(TicketType::class)->count([]));
    }

    public function testGuestIsRedirectedToLoginFromAdminDashboard(): void
    {
        $this->client->request('GET', '/admin');

        $this->assertResponseRedirects('/login');
    }

    public function testRegularUserCannotAccessAdminDashboard(): void
    {
        $customer = (new User())
            ->setEmail('customer@example.com')
            ->setFirstName('Test')
            ->setLastName('Customer')
            ->setPassword('not-a-real-hash')
            ->setRoles(['ROLE_USER'])
            ->setIsVerified(true);

        $this->em->persist($customer);
        $this->em->flush();

        $this->client->loginUser($customer);
        $this->client->request('GET', '/admin');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testNewEventRequiresAPoster(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/event/new');
        $this->assertResponseIsSuccessful();

        $start = new \DateTimeImmutable('+14 days');
        $form = $crawler->selectButton('Create')->form();
        $form['Event[title]'] = 'Event without a poster';
        $form['Event[slug]'] = 'event-without-a-poster';
        $form['Event[description]'] = 'Test that creating an event requires a poster.';
        $form['Event[price]'] = '25000';
        $form['Event[startAt]'] = $start->format('Y-m-d\TH:i');
        $form['Event[endAt]'] = $start->modify('+2 hours')->format('Y-m-d\TH:i');
        $form['Event[category]'] = (string) $this->concert->getCategory()->getId();
        $form['Event[venue]'] = (string) $this->concert->getVenue()->getId();

        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Please upload a poster.', $result->text());

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertNull($entityManager->getRepository(Event::class)->findOneBy([
            'slug' => 'event-without-a-poster',
        ]));
    }
}