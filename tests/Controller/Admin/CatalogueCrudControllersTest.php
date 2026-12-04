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
 * EasyAdmin CRUD for categories, venues, events and customers: create / edit /
 * validation, and the guards that stop deleting records that are still in use.
 * Ticket types and reservations have their own test classes.
 */
class CatalogueCrudControllersTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $john;
    private Category $music;
    private Category $theatre;
    private Venue $medina;
    private Venue $emptyHall;
    private Event $concert;
    private string $posterFile;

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
            ->setFirstName('Admin')
            ->setLastName('User')
            ->setPassword('not-a-real-hash')
            ->setRoles(['ROLE_ADMIN'])
            ->setIsVerified(true);
        $this->john = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setPhone('+216 20 000 000')
            ->setIsVerified(true);
        $this->music = (new Category())->setName('Music')->setSlug('music');
        $this->theatre = (new Category())->setName('Theatre')->setSlug('theatre');
        $this->medina = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
        $this->emptyHall = (new Venue())->setName('Empty Hall')->setAddress('1 Test Street')->setCity('Sousse')->setCapacity(50);
        // The edit form only keeps the current poster when the file exists on disk.
        $this->posterFile = 'test-poster-'.bin2hex(random_bytes(6)).'.jpg';
        @mkdir(self::postersDir(), 0775, true);
        file_put_contents(self::postersDir().'/'.$this->posterFile, 'fake poster');
        $this->concert = $this->makeEvent('Tunis Jazz Night', 'tunis-jazz-night');

        foreach ([$this->admin, $this->john, $this->music, $this->theatre, $this->medina, $this->emptyHall, $this->concert] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->client->loginUser($this->admin);
    }

    protected function tearDown(): void
    {
        @unlink(self::postersDir().'/'.$this->posterFile);
        parent::tearDown();
    }

    // ---- Categories -------------------------------------------------------

    public function testCategoryIsCreatedWithASlugBuiltFromItsName(): void
    {
        $crawler = $this->client->request('GET', '/admin/category/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $form['Category[name]'] = 'Stand Up Comedy';
        $form['Category[description]'] = 'Fake category for tests.';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $category = $this->em->getRepository(Category::class)->findOneBy(['name' => 'Stand Up Comedy']);
        $this->assertNotNull($category);
        $this->assertSame('stand-up-comedy', $category->getSlug());
    }

    public function testCategoryNameMustBeFilledInAndUnique(): void
    {
        $crawler = $this->client->request('GET', '/admin/category/new');
        $form = $crawler->selectButton('Create')->form();
        $form['Category[name]'] = '';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);

        $crawler = $this->client->request('GET', '/admin/category/new');
        $form = $crawler->selectButton('Create')->form();
        $form['Category[name]'] = 'Music';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);

        $this->assertSame(2, $this->em->getRepository(Category::class)->count([]));
    }

    public function testCategoryCanBeRenamed(): void
    {
        $crawler = $this->client->request('GET', '/admin/category/'.$this->theatre->getId().'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Theatre', $crawler->filter('#Category_name')->attr('value'));

        $form = $crawler->selectButton('Save changes')->form();
        $form['Category[name]'] = 'Theatre and Dance';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $this->assertSame('Theatre and Dance', $this->em->getRepository(Category::class)->find($this->theatre->getId())->getName());
    }

    public function testCategoryWithoutEventsCanBeDeleted(): void
    {
        $this->deleteThroughTheIndex('/admin/category', $this->theatre->getId());

        $this->assertResponseRedirects();
        $this->em->clear();
        $this->assertNull($this->em->getRepository(Category::class)->find($this->theatre->getId()));
    }

    public function testCategoryWithEventsCannotBeDeleted(): void
    {
        $this->deleteThroughTheIndex('/admin/category', $this->music->getId());

        $this->assertResponseRedirects();
        $this->assertStringContainsString(
            'This category cannot be deleted because it still has events.',
            $this->client->followRedirect()->filter('.alert-warning')->text(),
        );
        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Category::class)->find($this->music->getId()));
        $this->assertNotNull($this->em->getRepository(Event::class)->find($this->concert->getId()));
    }

    public function testDeleteNeedsAValidCsrfToken(): void
    {
        $this->client->request('POST', '/admin/category/'.$this->theatre->getId().'/delete', ['token' => 'forged']);

        // EasyAdmin sends the admin away without deleting anything.
        $this->assertResponseRedirects('/admin');
        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Category::class)->find($this->theatre->getId()));
    }

    // ---- Venues -----------------------------------------------------------

    public function testVenueIsCreatedAndEdited(): void
    {
        $crawler = $this->client->request('GET', '/admin/venue/new');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Create')->form();
        $form['Venue[name]'] = 'Carthage Arena';
        $form['Venue[address]'] = '5 Rue du Port';
        $form['Venue[city]'] = 'Carthage';
        $form['Venue[capacity]'] = '300';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $venue = $this->em->getRepository(Venue::class)->findOneBy(['name' => 'Carthage Arena']);
        $this->assertNotNull($venue);
        $this->assertSame(300, $venue->getCapacity());

        $crawler = $this->client->request('GET', '/admin/venue/'.$venue->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Venue[city]'] = 'La Marsa';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $this->assertSame('La Marsa', $this->em->getRepository(Venue::class)->find($venue->getId())->getCity());
    }

    public function testVenueValidationErrorsKeepTheFormOpen(): void
    {
        $crawler = $this->client->request('GET', '/admin/venue/new');
        $form = $crawler->selectButton('Create')->form();
        $form['Venue[name]'] = '';
        $form['Venue[address]'] = '';
        $form['Venue[city]'] = '';
        $form['Venue[capacity]'] = '0';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(2, $this->em->getRepository(Venue::class)->count([]));
    }

    public function testVenueWithoutEventsCanBeDeletedButAVenueInUseCannot(): void
    {
        $this->deleteThroughTheIndex('/admin/venue', $this->emptyHall->getId());
        $this->assertResponseRedirects();
        $this->em->clear();
        $this->assertNull($this->em->getRepository(Venue::class)->find($this->emptyHall->getId()));

        $this->deleteThroughTheIndex('/admin/venue', $this->medina->getId());
        $this->assertResponseRedirects();
        $this->assertStringContainsString(
            'This venue cannot be deleted because it still has events.',
            $this->client->followRedirect()->filter('.alert-warning')->text(),
        );
        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Venue::class)->find($this->medina->getId()));
    }

    // ---- Events -----------------------------------------------------------

    public function testEventIndexListsEventsWithStatus(): void
    {
        $crawler = $this->client->request('GET', '/admin/event');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Tunis Jazz Night', $crawler->text());
        $this->assertStringContainsString('tunis-jazz-night', $crawler->text());
    }

    public function testEventCanBeEditedAndCancelledWithoutNewPoster(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Tunis Jazz Night', $crawler->filter('#Event_title')->attr('value'));

        $form = $crawler->selectButton('Save changes')->form();
        $form['Event[title]'] = 'Tunis Jazz Night (late show)';
        $form['Event[status]'] = '2'; // Draft = 0, Published = 1, Cancelled = 2
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $event = $this->em->getRepository(Event::class)->find($this->concert->getId());
        $this->assertSame('Tunis Jazz Night (late show)', $event->getTitle());
        $this->assertSame(EventStatus::Cancelled, $event->getStatus());
        $this->assertSame($this->posterFile, $event->getPosterFilename());
    }

    public function testEventSlugAcceptsOnlyLowercaseLettersNumbersAndHyphens(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Event[slug]'] = 'Tunis Jazz_Night!';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Use only lowercase letters, numbers, and hyphens in the slug.', $result->text());
        $this->em->clear();
        $this->assertSame('tunis-jazz-night', $this->em->getRepository(Event::class)->find($this->concert->getId())->getSlug());
    }

    public function testEventMustEndAfterItStarts(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $start = $form['Event[startAt]']->getValue();
        $form['Event[endAt]'] = $start;
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testEventWithTicketTypesCannotBeDeleted(): void
    {
        $standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(10);
        $this->concert->addTicketType($standard);
        $this->em->persist($standard);
        $this->em->flush();

        $this->deleteThroughTheIndex('/admin/event', $this->concert->getId());

        $this->assertResponseRedirects();
        $this->assertStringContainsString(
            'This event has ticket types or reservations and cannot be deleted. Set its status to Cancelled instead.',
            $this->client->followRedirect()->filter('.alert-warning')->text(),
        );
        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Event::class)->find($this->concert->getId()));
    }

    public function testEventWithoutTicketTypesOrReservationsCanBeDeleted(): void
    {
        $this->deleteThroughTheIndex('/admin/event', $this->concert->getId());

        $this->assertResponseRedirects();
        $this->em->clear();
        $this->assertNull($this->em->getRepository(Event::class)->find($this->concert->getId()));
    }

    // ---- Customers (read-only) --------------------------------------------

    public function testCustomerIndexAndDetailShowDataButNeverThePasswordHash(): void
    {
        $crawler = $this->client->request('GET', '/admin/user');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('john.doe@example.com', $crawler->text());
        $this->assertCount(0, $crawler->filter('a[href$="/admin/user/new"]'));

        $detail = $this->client->request('GET', '/admin/user/'.$this->john->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('+216 20 000 000', $detail->text());
        $this->assertStringNotContainsString('not-a-real-hash', (string) $this->client->getResponse()->getContent());

        $search = $this->client->request('GET', '/admin/user?query=doe');
        $this->assertStringContainsString('john.doe@example.com', $search->text());
        $this->assertStringNotContainsString('admin@example.com', $search->filter('table')->text());
    }

    public function testCustomersCannotBeCreatedEditedOrDeletedInTheAdmin(): void
    {
        $id = $this->john->getId();

        $this->client->request('GET', '/admin/user/new');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/user/'.$id.'/edit');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/user/'.$id.'/delete', ['token' => 'any']);
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(User::class)->find($id));
    }

    // ---- helpers ----------------------------------------------------------

    /**
     * Posts the delete form the way the index page does (with its CSRF token).
     */
    private function deleteThroughTheIndex(string $indexUrl, int $id): void
    {
        $crawler = $this->client->request('GET', $indexUrl);
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="token"]')->attr('value');

        $this->client->request('POST', $indexUrl.'/'.$id.'/delete', ['token' => $token]);
    }

    private static function postersDir(): string
    {
        return self::getContainer()->getParameter('kernel.project_dir').'/public/uploads/posters';
    }

    private function makeEvent(string $title, string $slug): Event
    {
        $start = new \DateTimeImmutable('+10 days');

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A fake event for tests.')
            ->setPrice(25000)
            ->setPosterFilename($this->posterFile)
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($this->music)
            ->setVenue($this->medina);
    }
}
