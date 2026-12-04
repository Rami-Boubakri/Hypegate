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
 * Everything under /admin needs ROLE_ADMIN: anonymous visitors are sent to the
 * login page, customers get a 403, administrators see the pages.
 * The reservation pages have their own access tests in ReservationCrudControllerTest.
 */
class AdminAccessTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $john;
    private Category $category;
    private Venue $venue;
    private Event $concert;
    private TicketType $standard;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->admin = $this->makeUser('admin@example.com', 'Admin', 'User', ['ROLE_ADMIN']);
        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe', []);
        $this->category = (new Category())->setName('Music')->setSlug('music');
        $this->venue = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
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
            ->setCategory($this->category)
            ->setVenue($this->venue);
        $this->standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(10);
        $this->concert->addTicketType($this->standard);

        foreach ([$this->admin, $this->john, $this->category, $this->venue, $this->concert, $this->standard] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testAnonymousVisitorsAreSentToTheLoginPage(): void
    {
        foreach ($this->adminUrls() as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseRedirects('/login', null, 'GET '.$url);
        }

        $this->client->request('POST', $this->customerStatusUrl(), ['enabled' => '0', '_token' => 'x']);
        $this->assertResponseRedirects('/login');
        $this->assertTrue($this->reload($this->john)->isEnabled());
    }

    public function testCustomersGetForbiddenEverywhereInTheAdmin(): void
    {
        $this->client->loginUser($this->john);

        foreach ($this->adminUrls() as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseStatusCodeSame(403, 'GET '.$url);
        }

        foreach ([
            '/admin/category/'.$this->category->getId().'/delete',
            '/admin/venue/'.$this->venue->getId().'/delete',
            '/admin/event/'.$this->concert->getId().'/delete',
            '/admin/ticket-type/'.$this->standard->getId().'/delete',
        ] as $url) {
            $this->client->request('POST', $url, ['token' => 'any']);
            $this->assertResponseStatusCodeSame(403, 'POST '.$url);
        }

        $this->client->request('POST', $this->customerStatusUrl(), ['enabled' => '0', '_token' => 'x']);
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Category::class)->find($this->category->getId()));
        $this->assertNotNull($this->em->getRepository(Venue::class)->find($this->venue->getId()));
        $this->assertNotNull($this->em->getRepository(Event::class)->find($this->concert->getId()));
        $this->assertNotNull($this->em->getRepository(TicketType::class)->find($this->standard->getId()));
        $this->assertTrue($this->reload($this->john)->isEnabled());
    }

    public function testAdminSeesTheDashboardAndEveryIndexPage(): void
    {
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Dashboard statistics', $crawler->text());
        foreach (['/admin/category', '/admin/venue', '/admin/event', '/admin/ticket-type', '/admin/reservation', '/admin/user'] as $link) {
            $this->assertGreaterThan(0, $crawler->filter(sprintf('a[href$="%s"]', $link))->count(), 'Menu link '.$link);
        }

        $expected = [
            '/admin/category' => 'Music',
            '/admin/venue' => 'Medina Hall',
            '/admin/event' => 'Tunis Jazz Night',
            '/admin/ticket-type' => 'Standard',
            '/admin/user' => 'john.doe@example.com',
        ];
        foreach ($expected as $url => $text) {
            $page = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
            $this->assertStringContainsString($text, $page->text(), $url);
            $this->assertStringNotContainsString('not-a-real-hash', (string) $this->client->getResponse()->getContent(), $url);
        }
    }

    public function testAdminSeesDetailAndNewPages(): void
    {
        $this->client->loginUser($this->admin);

        foreach ([
            '/admin/category/'.$this->category->getId(),
            '/admin/venue/'.$this->venue->getId(),
            '/admin/event/'.$this->concert->getId(),
            '/admin/ticket-type/'.$this->standard->getId(),
            '/admin/user/'.$this->john->getId(),
            '/admin/category/new',
            '/admin/venue/new',
            '/admin/event/new',
            '/admin/ticket-type/new',
        ] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
        }
    }

    public function testUnknownAdminRecordIsNotFound(): void
    {
        $this->client->loginUser($this->admin);

        $this->client->request('GET', '/admin/category/999999');
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/user/999999');
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @return list<string>
     */
    private function adminUrls(): array
    {
        return [
            '/admin',
            '/admin/category',
            '/admin/category/new',
            '/admin/category/'.$this->category->getId(),
            '/admin/category/'.$this->category->getId().'/edit',
            '/admin/venue',
            '/admin/venue/new',
            '/admin/venue/'.$this->venue->getId().'/edit',
            '/admin/event',
            '/admin/event/new',
            '/admin/event/'.$this->concert->getId(),
            '/admin/event/'.$this->concert->getId().'/edit',
            '/admin/ticket-type',
            '/admin/ticket-type/new',
            '/admin/ticket-type/'.$this->standard->getId().'/edit',
            '/admin/user',
            '/admin/user/'.$this->john->getId(),
        ];
    }

    private function customerStatusUrl(): string
    {
        return '/admin/customers/'.$this->john->getId().'/status';
    }

    private function reload(User $user): User
    {
        $this->em->clear();

        return $this->em->getRepository(User::class)->find($user->getId());
    }

    /**
     * @param list<string> $roles
     */
    private function makeUser(string $email, string $firstName, string $lastName, array $roles): User
    {
        return (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPassword('not-a-real-hash')
            ->setRoles($roles)
            ->setIsVerified(true);
    }
}
