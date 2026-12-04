<?php

namespace App\Tests\Controller\Admin;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Service\CheckoutService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Functional tests for EasyAdmin ReservationCrudController (/admin/reservation).
 */
class ReservationCrudControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $jane;
    private User $admin;
    private Venue $venue;
    private Event $concert;
    private TicketType $standard;
    private Reservation $johnConfirmed;
    private Reservation $janeCancelled;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe');
        $this->jane = $this->makeUser('jane.doe@example.com', 'Jane', 'Doe');
        $this->admin = $this->makeUser('admin@example.com', 'Admin', 'User', ['ROLE_ADMIN']);

        $category = (new Category())->setName('Music')->setSlug('music');
        $this->venue = (new Venue())->setName('Medina Concert Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(2);
        $this->concert = $this->makeEvent('Tunis Jazz Night', 'tunis-jazz-night', 25000, '+10 days', $category, $this->venue);

        $this->em->persist($this->john);
        $this->em->persist($this->jane);
        $this->em->persist($this->admin);
        $this->em->persist($category);
        $this->em->persist($this->venue);
        $this->em->persist($this->concert);

        // 2 Standard tickets, both sold to John (Jane's booking was cancelled).
        $this->standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(2)->setSold(2);
        $this->concert->addTicketType($this->standard);
        $this->em->persist($this->standard);

        $this->johnConfirmed = $this->makeReservation($this->john, 'EVT-JOHN24', ReservationStatus::Confirmed, $this->standard, 2);
        $this->janeCancelled = $this->makeReservation($this->jane, 'EVT-JANE24', ReservationStatus::Cancelled, $this->standard, 1);

        $this->em->persist($this->johnConfirmed);
        $this->em->persist($this->janeCancelled);
        $this->em->flush();
    }

    public function testAnonymousRedirectsAndNonAdminGets403(): void
    {
        $id = (int) $this->johnConfirmed->getId();

        $this->client->request('GET', '/admin/reservation');
        $this->assertResponseRedirects('/login');

        $this->client->request('GET', '/admin/reservation/'.$id);
        $this->assertResponseRedirects('/login');

        $this->client->request('POST', '/admin/reservation/'.$id.'/cancel', ['_token' => 'x']);
        $this->assertResponseRedirects('/login');

        $this->client->loginUser($this->john);

        $this->client->request('GET', '/admin/reservation');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/reservation/'.$id);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/reservation/'.$id.'/edit');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/reservation/'.$id.'/cancel', ['_token' => 'x']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminSeesIndexSearchAndStatusFilterWithoutPasswordHash(): void
    {
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/admin/reservation');
        $this->assertResponseIsSuccessful();

        $text = $crawler->text();
        $this->assertStringContainsString('EVT-JOHN24', $text);
        $this->assertStringContainsString('john.doe@example.com', $text);
        $this->assertStringContainsString('50.000 TND', $text);
        $this->assertStringContainsString('EVT-JANE24', $text);
        $this->assertStringContainsString('jane.doe@example.com', $text);
        $this->assertStringContainsString('25.000 TND', $text);
        $this->assertStringNotContainsString('not-a-real-hash', (string) $this->client->getResponse()->getContent());

        // Sidebar includes Reservations link.
        $this->assertGreaterThan(0, $crawler->filter('a[href$="/admin/reservation"]')->count());

        // Search by reference.
        $searchRef = $this->client->request('GET', '/admin/reservation?query=EVT-JOHN24');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('EVT-JOHN24', $searchRef->text());
        $this->assertStringNotContainsString('EVT-JANE24', $searchRef->text());

        // Search by user email.
        $searchEmail = $this->client->request('GET', '/admin/reservation?query=jane.doe@example.com');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('EVT-JANE24', $searchEmail->text());
        $this->assertStringNotContainsString('EVT-JOHN24', $searchEmail->text());

        // Filter by status = cancelled.
        $filtered = $this->client->request('GET', '/admin/reservation?filters%5Bstatus%5D%5Bcomparison%5D=%3D&filters%5Bstatus%5D%5Bvalue%5D=cancelled');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('EVT-JANE24', $filtered->text());
        $this->assertStringNotContainsString('EVT-JOHN24', $filtered->text());
    }

    public function testAdminDetailShowsItemsAndEscapesEventTitle(): void
    {
        $this->client->loginUser($this->admin);
        $id = (int) $this->johnConfirmed->getId();
        $ticketCode = $this->johnConfirmed->getItems()->first()->getTicketCode();

        $crawler = $this->client->request('GET', '/admin/reservation/'.$id);
        $this->assertResponseIsSuccessful();
        $text = $crawler->text();

        $this->assertStringContainsString('EVT-JOHN24', $text);
        $this->assertStringContainsString('john.doe@example.com', $text);
        $this->assertStringContainsString('Tunis Jazz Night', $text);
        $this->assertStringContainsString('Medina Concert Hall, Tunis', $text);
        $this->assertStringContainsString('25.000 TND', $text);
        $this->assertStringContainsString('50.000 TND', $text);
        $this->assertStringContainsString($ticketCode, $text);

        // XSS check on event title inside embedded items table.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $concert = $em->getRepository(Event::class)->find($this->concert->getId());
        $concert->setTitle('<script>alert(1)</script>');
        $em->flush();

        $xssCrawler = $this->client->request('GET', '/admin/reservation/'.$id);
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $content);
        $this->assertStringNotContainsString('<script>alert(1)', $content);
    }

    public function testNewAndDeleteActionsAreDisabledAndRefused(): void
    {
        $this->client->loginUser($this->admin);
        $id = (int) $this->johnConfirmed->getId();

        $crawler = $this->client->request('GET', '/admin/reservation');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[href$="/admin/reservation/new"]'));
        $this->assertCount(0, $crawler->filter('[data-action-name="delete"]'));

        $this->client->request('GET', '/admin/reservation/new');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/reservation/'.$id.'/delete', ['token' => 'any']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/reservation/batch-delete', [
            'batchActionName' => 'batchDelete',
            'entityFqcn' => Reservation::class,
            'batchActionCsrfToken' => 'any',
            'batchActionEntityIds' => [$id],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Reservation::class)->find($id));
    }

    public function testAdminCancelActionChecksMethodCsrfCancelsPastAndFreesSeats(): void
    {
        $this->client->loginUser($this->admin);
        $id = (int) $this->johnConfirmed->getId();

        // GET on POST-only cancel route -> 405.
        $this->client->request('GET', '/admin/reservation/'.$id.'/cancel');
        $this->assertResponseStatusCodeSame(405);

        // Forged or missing CSRF -> 403.
        $this->client->request('POST', '/admin/reservation/'.$id.'/cancel', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/reservation/'.$id.'/cancel');
        $this->assertResponseStatusCodeSame(403);

        // Move event start time into the past: admin cancel still works for refunds/corrections.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $concert = $em->getRepository(Event::class)->find($this->concert->getId());
        $concert->setStartAt(new \DateTimeImmutable('-2 hours'));
        $em->flush();

        $detailCrawler = $this->client->request('GET', '/admin/reservation/'.$id);
        $cancelAction = sprintf('/admin/reservation/%d/cancel', $id);
        $formNode = $detailCrawler->filter(sprintf('form[action*="%s"] input[name="_token"]', $cancelAction));
        $this->assertGreaterThan(0, $formNode->count());
        $csrfToken = (string) $formNode->attr('value');

        $this->client->request('POST', $cancelAction, ['_token' => $csrfToken]);
        $this->assertResponseRedirects('/admin/reservation/'.$id);
        $afterCrawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Reservation EVT-JOHN24 has been cancelled', $afterCrawler->text());
        $this->assertCount(0, $afterCrawler->filter(sprintf('form[action*="%s"]', $cancelAction)));

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $em->getRepository(Reservation::class)->find($id);
        $this->assertSame(ReservationStatus::Cancelled, $reloaded->getStatus());
        $this->assertSame(0, $this->soldInDatabase());

        // Move event back to the future and confirm Jane can book the 2 released tickets.
        $concert = $em->getRepository(Event::class)->find($this->concert->getId());
        $concert->setStartAt(new \DateTimeImmutable('+10 days'));
        $em->flush();

        $checkout = static::getContainer()->get(CheckoutService::class);
        $janeUser = $em->getRepository(User::class)->find($this->jane->getId());
        $newBooking = $checkout->checkout($janeUser, [$this->standard->getId() => 2]);
        $this->assertSame(ReservationStatus::Confirmed, $newBooking->getStatus());

        // Cancelling an already-cancelled reservation is a safe no-op with warning flash.
        $this->client->request('POST', $cancelAction, ['_token' => $csrfToken]);
        $this->assertResponseRedirects('/admin/reservation/'.$id);
        $secondAttempt = $this->client->followRedirect();
        $this->assertStringContainsString('Only confirmed reservations can be cancelled.', $secondAttempt->text());
    }

    public function testEditAllowsStatusChangeOnlyAndEnforcesSafeTransitions(): void
    {
        $this->client->loginUser($this->admin);
        $johnId = (int) $this->johnConfirmed->getId();
        $janeId = (int) $this->janeCancelled->getId();

        // Reference and totalAmount are disabled; items and user are not editable on the form.
        $editCrawler = $this->client->request('GET', '/admin/reservation/'.$johnId.'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSame('disabled', $editCrawler->filter('#Reservation_reference')->attr('disabled'));
        $this->assertSame('disabled', $editCrawler->filter('#Reservation_totalAmount')->attr('disabled'));
        $this->assertCount(0, $editCrawler->filter('#Reservation_user'));
        $this->assertCount(0, $editCrawler->filter('#Reservation_items'));

        // Disallow Confirmed -> Pending.
        $form = $editCrawler->selectButton('Save changes')->form();
        $form['Reservation[status]'] = ReservationStatus::Pending->value;
        $invalidCrawler = $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('A confirmed reservation cannot be moved back to Pending.', $invalidCrawler->text());

        // Even if POST tries to tamper reference/totalAmount, disabled fields are ignored; Confirmed -> Cancelled works via Reservation::cancel().
        $editCrawler = $this->client->request('GET', '/admin/reservation/'.$johnId.'/edit');
        $csrfValue = (string) $editCrawler->filter('input[name="Reservation[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/reservation/'.$johnId.'/edit', [
            'Reservation' => [
                '_token' => $csrfValue,
                'reference' => 'EVT-HACKED',
                'totalAmount' => 1,
                'status' => ReservationStatus::Cancelled->value,
            ],
        ]);
        $this->assertResponseRedirects('/admin/reservation');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $reloadedJohn = $em->getRepository(Reservation::class)->find($johnId);
        $this->assertSame('EVT-JOHN24', $reloadedJohn->getReference());
        $this->assertSame(50000, $reloadedJohn->getTotalAmount());
        $this->assertSame(ReservationStatus::Cancelled, $reloadedJohn->getStatus());
        // Cancelling from the edit form also gives the 2 tickets back.
        $this->assertSame(0, $this->soldInDatabase());

        // Disallow Cancelled -> Confirmed.
        $janeEditCrawler = $this->client->request('GET', '/admin/reservation/'.$janeId.'/edit');
        $janeForm = $janeEditCrawler->selectButton('Save changes')->form();
        $janeForm['Reservation[status]'] = ReservationStatus::Confirmed->value;
        $reactivateCrawler = $this->client->submit($janeForm);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('A cancelled reservation cannot be reactivated.', $reactivateCrawler->text());

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $this->assertSame(ReservationStatus::Cancelled, $em->getRepository(Reservation::class)->find($janeId)->getStatus());

        // Pending -> Confirmed checks the tickets left of each ticket type.
        $johnUser = $em->getRepository(User::class)->find($this->john->getId());
        $standard = $em->getRepository(TicketType::class)->find($this->standard->getId());
        $confirmedOne = $this->makeReservation($johnUser, 'EVT-CONF01', ReservationStatus::Confirmed, $standard, 1);
        $standard->setSold(1);
        $pendingTwo = $this->makeReservation($johnUser, 'EVT-PEND02', ReservationStatus::Pending, $standard, 2);
        $em->persist($confirmedOne);
        $em->persist($pendingTwo);
        $em->flush();
        $pendingId = (int) $pendingTwo->getId();

        // 2 Standard tickets, 1 sold, so confirming 2 fails.
        $pendEditCrawler = $this->client->request('GET', '/admin/reservation/'.$pendingId.'/edit');
        $pendForm = $pendEditCrawler->selectButton('Save changes')->form();
        $pendForm['Reservation[status]'] = ReservationStatus::Confirmed->value;
        $overflowCrawler = $this->client->submit($pendForm);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Not enough "Standard" tickets left for "Tunis Jazz Night" (1 remaining).', $overflowCrawler->text());
        $em->clear();
        $this->assertSame(ReservationStatus::Pending, $em->getRepository(Reservation::class)->find($pendingId)->getStatus());
        $this->assertSame(1, $this->soldInDatabase());

        // Raise the Standard quantity to 3 (venue capacity too) -> Pending -> Confirmed succeeds.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $venue = $em->getRepository(Venue::class)->find($this->venue->getId());
        $venue->setCapacity(3);
        $em->getRepository(TicketType::class)->find($this->standard->getId())->setQuantity(3);
        $em->flush();

        $pendEditCrawler = $this->client->request('GET', '/admin/reservation/'.$pendingId.'/edit');
        $pendForm = $pendEditCrawler->selectButton('Save changes')->form();
        $pendForm['Reservation[status]'] = ReservationStatus::Confirmed->value;
        $this->client->submit($pendForm);
        $this->assertResponseRedirects('/admin/reservation');

        $em->clear();
        $this->assertSame(ReservationStatus::Confirmed, $em->getRepository(Reservation::class)->find($pendingId)->getStatus());
        // Confirming took the 2 tickets: 1 + 2 = 3 sold.
        $this->assertSame(3, $this->soldInDatabase());
    }

    public function testPendingReservationBookedBeforeTicketTypesCannotBeConfirmed(): void
    {
        // An old pending booking with no ticket type (made before ticket types existed).
        $legacy = (new Reservation())
            ->setUser($this->john)
            ->setReference('EVT-OLD001')
            ->setStatus(ReservationStatus::Pending)
            ->addItem((new ReservationItem())->setEvent($this->concert)->setQuantity(1)->setUnitPrice(25000));
        $this->em->persist($legacy);
        $this->em->flush();
        $legacyId = (int) $legacy->getId();

        $this->client->loginUser($this->admin);
        $editCrawler = $this->client->request('GET', '/admin/reservation/'.$legacyId.'/edit');
        $form = $editCrawler->selectButton('Save changes')->form();
        $form['Reservation[status]'] = ReservationStatus::Confirmed->value;
        $crawler = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('was booked before ticket types existed', $crawler->text());
        $this->em->clear();
        $this->assertSame(ReservationStatus::Pending, $this->em->getRepository(Reservation::class)->find($legacyId)->getStatus());
        $this->assertSame(2, $this->soldInDatabase());
    }

    public function testAdminDetailShowsTicketTypeName(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/reservation/'.$this->johnConfirmed->getId());

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Standard', $crawler->filter('table')->last()->text());
    }

    public function testAdminCancelFormUsesConfirmControllerAndLoadsAdminEntrypoint(): void
    {
        $this->client->loginUser($this->admin);
        $id = (int) $this->johnConfirmed->getId();
        $cancelAction = sprintf('/admin/reservation/%d/cancel', $id);

        foreach (['/admin/reservation', '/admin/reservation/'.$id] as $url) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful();

            $form = $crawler->filter(sprintf('form[action*="%s"]', $cancelAction));
            $this->assertGreaterThan(0, $form->count(), 'Expected a cancel form on '.$url);
            $this->assertSame('confirm', $form->attr('data-controller'));
            $this->assertSame('submit->confirm#ask', $form->attr('data-action'));
            $this->assertStringContainsString('EVT-JOHN24', (string) $form->attr('data-confirm-message-value'));
            $this->assertSame('Yes, cancel', $form->attr('data-confirm-confirm-label-value'));

            $html = $this->client->getResponse()->getContent();
            $this->assertIsString($html);
            $this->assertMatchesRegularExpression('/["\']admin["\']/', $html);
            $this->assertStringContainsString('confirm_controller', $html);
        }
    }

    private function soldInDatabase(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT sold FROM ticket_type WHERE id = ?', [$this->standard->getId()]);
    }

    /**
     * @param list<string> $roles
     */
    private function makeUser(string $email, string $firstName, string $lastName, array $roles = []): User
    {
        return (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPassword('not-a-real-hash')
            ->setRoles($roles)
            ->setIsVerified(true);
    }

    private function makeEvent(string $title, string $slug, int $price, string $startModifier, Category $category, Venue $venue): Event
    {
        $start = new \DateTimeImmutable($startModifier);

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A test event.')
            ->setPrice($price)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);
    }

    private function makeReservation(
        User $user,
        string $reference,
        ReservationStatus $status,
        TicketType $ticketType,
        int $quantity,
    ): Reservation {
        $item = (new ReservationItem())
            ->setEvent($ticketType->getEvent())
            ->setTicketType($ticketType)
            ->setQuantity($quantity)
            ->setUnitPrice($ticketType->getPrice());

        return (new Reservation())
            ->setUser($user)
            ->setReference($reference)
            ->setStatus($status)
            ->addItem($item);
    }
}