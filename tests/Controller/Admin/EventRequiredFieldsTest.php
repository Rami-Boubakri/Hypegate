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
use Symfony\Component\DomCrawler\Form;

/**
 * Emptying a required date or number field in EasyAdmin used to end in a 500
 * (a typed setter received null). It must show a normal validation error and
 * save nothing.
 */
class EventRequiredFieldsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Category $music;
    private Venue $medina;
    private Event $concert;
    private TicketType $standard;
    private \DateTimeImmutable $start;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $admin = (new User())
            ->setEmail('admin@example.com')
            ->setFirstName('Admin')
            ->setLastName('User')
            ->setPassword('not-a-real-hash')
            ->setRoles(['ROLE_ADMIN'])
            ->setIsVerified(true);
        $this->music = (new Category())->setName('Music')->setSlug('music');
        $this->medina = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
        $this->start = (new \DateTimeImmutable('+10 days'))->setTime(20, 0);
        $this->concert = (new Event())
            ->setTitle('Tunis Jazz Night')
            ->setSlug('tunis-jazz-night')
            ->setDescription('A fake event for tests.')
            ->setPrice(25000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($this->start)
            ->setEndAt($this->start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($this->music)
            ->setVenue($this->medina);
        $this->standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(10);
        $this->concert->addTicketType($this->standard);

        foreach ([$admin, $this->music, $this->medina, $this->concert, $this->standard] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->client->loginUser($admin);
    }

    public function testNewEventWithoutStartDateShowsAValidationError(): void
    {
        $form = $this->filledNewEventForm();
        $form['Event[startAt]'] = '';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Please choose a start date.', $result->text());
        $this->assertNull($this->em->getRepository(Event::class)->findOneBy(['slug' => 'new-test-event']));
    }

    public function testNewEventWithoutEndDateShowsAValidationError(): void
    {
        $form = $this->filledNewEventForm();
        $form['Event[endAt]'] = '';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Please choose an end date.', $result->text());
        $this->assertNull($this->em->getRepository(Event::class)->findOneBy(['slug' => 'new-test-event']));
    }

    public function testClearingDatesOrPriceOfAnExistingEventShowsErrorsAndKeepsTheData(): void
    {
        $cases = [
            'Event[startAt]' => 'Please choose a start date.',
            'Event[endAt]' => 'Please choose an end date.',
            'Event[price]' => 'Please enter a price.',
        ];

        foreach ($cases as $field => $message) {
            $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
            $form = $crawler->selectButton('Save changes')->form();
            $form[$field] = '';
            $result = $this->client->submit($form);

            $this->assertResponseStatusCodeSame(422, $field);
            $this->assertStringContainsString($message, $result->text(), $field);
        }

        $this->em->clear();
        $saved = $this->em->getRepository(Event::class)->find($this->concert->getId());
        $this->assertEquals($this->start, $saved->getStartAt());
        $this->assertEquals($this->start->modify('+3 hours'), $saved->getEndAt());
        $this->assertSame(25000, $saved->getPrice());
    }

    public function testClearingVenueCapacityShowsAnErrorAndKeepsTheData(): void
    {
        $crawler = $this->client->request('GET', '/admin/venue/'.$this->medina->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Venue[capacity]'] = '';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Please enter the venue capacity.', $result->text());
        $this->em->clear();
        $this->assertSame(100, $this->em->getRepository(Venue::class)->find($this->medina->getId())->getCapacity());
    }

    public function testClearingTicketTypeQuantityOrPriceShowsErrorsAndKeepsTheData(): void
    {
        $cases = [
            'TicketType[quantity]' => 'Please enter a quantity.',
            'TicketType[price]' => 'Please enter a price.',
        ];

        foreach ($cases as $field => $message) {
            $crawler = $this->client->request('GET', '/admin/ticket-type/'.$this->standard->getId().'/edit');
            $form = $crawler->selectButton('Save changes')->form();
            $form[$field] = '';
            $result = $this->client->submit($form);

            $this->assertResponseStatusCodeSame(422, $field);
            $this->assertStringContainsString($message, $result->text(), $field);
        }

        $this->em->clear();
        $saved = $this->em->getRepository(TicketType::class)->find($this->standard->getId());
        $this->assertSame(10, $saved->getQuantity());
        $this->assertSame(25000, $saved->getPrice());
    }

    public function testSettersAcceptNullSoValidationCanReportIt(): void
    {
        $event = (new Event())->setStartAt(null)->setEndAt(null)->setPrice(null);
        $this->assertNull($event->getStartAt());
        $this->assertNull($event->getEndAt());
        $this->assertNull($event->getPrice());

        $this->assertNull((new Venue())->setCapacity(null)->getCapacity());

        $ticketType = (new TicketType())->setQuantity(null)->setPrice(null);
        $this->assertNull($ticketType->getQuantity());
        $this->assertNull($ticketType->getPrice());
        $this->assertSame(0, $ticketType->getTicketsLeft());
    }

    /**
     * The new-event form with every required field filled in (no poster upload:
     * the start/end checks run before the poster check would matter).
     */
    private function filledNewEventForm(): Form
    {
        $crawler = $this->client->request('GET', '/admin/event/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $form['Event[title]'] = 'New test event';
        $form['Event[slug]'] = 'new-test-event';
        $form['Event[description]'] = 'A fake event for tests.';
        $form['Event[price]'] = '10000';
        $form['Event[startAt]'] = $this->start->modify('+7 days')->format('Y-m-d\TH:i');
        $form['Event[endAt]'] = $this->start->modify('+7 days 2 hours')->format('Y-m-d\TH:i');
        $form['Event[category]'] = (string) $this->music->getId();
        $form['Event[venue]'] = (string) $this->medina->getId();

        return $form;
    }
}
