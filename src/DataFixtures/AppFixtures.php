<?php

namespace App\DataFixtures;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Development fixtures for Hypegate.
 *
 * `symfony console doctrine:fixtures:load` purges the database first, then
 * reloads everything in this class, including the fake test users. That is
 * the recommended way to reset catalogue data. Use `--append` only if you
 * need to keep existing rows; it will fail if the unique emails or slugs
 * already exist.
 *
 * Demo posters live in src/DataFixtures/posters/ and are copied into the
 * git-ignored public/uploads/posters/ on every load.
 */
class AppFixtures extends Fixture
{
    public const TEST_PASSWORD = 'Hypegate#Test2026!';

    public function __construct(
        private UserPasswordHasherInterface $passwordHasher,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $users = $this->loadUsers($manager);
        $categories = $this->loadCategories($manager);
        $venues = $this->loadVenues($manager);
        $events = $this->loadEvents($manager, $categories, $venues);
        $standardTickets = $this->loadTicketTypes($manager, $events);
        $this->loadReservations($manager, $users, $events, $standardTickets);

        $manager->flush();
    }

    /**
     * @return array<string, User> indexed by email
     */
    private function loadUsers(ObjectManager $manager): array
    {
        $definitions = [
            ['john.doe@example.com', 'John', 'Doe', '+216 20 000 000', true],
            ['jane.doe@example.com', 'Jane', 'Doe', '+216 20 000 001', true],
            ['alice.smith@example.com', 'Alice', 'Smith', '+216 20 000 002', true],
            // Not verified: can log in and fill a cart, but cannot check out.
            ['bob.martin@example.com', 'Bob', 'Martin', '+216 20 000 003', false],
        ];

        $users = [];
        foreach ($definitions as [$email, $firstName, $lastName, $phone, $verified]) {
            $user = new User();
            $user->setEmail($email);
            $user->setFirstName($firstName);
            $user->setLastName($lastName);
            $user->setPhone($phone);
            $user->setPassword($this->passwordHasher->hashPassword($user, self::TEST_PASSWORD));
            $user->setIsVerified($verified);
            $manager->persist($user);
            $users[$email] = $user;
        }

        $adminPassword = $_SERVER['HYPEGATE_DEMO_ADMIN_PASSWORD']
            ?? $_ENV['HYPEGATE_DEMO_ADMIN_PASSWORD']
            ?? '';

        if ($adminPassword !== '') {
            $admin = new User();
            $admin->setEmail('admin@example.com');
            $admin->setFirstName('Demo');
            $admin->setLastName('Admin');
            $admin->setRoles(['ROLE_ADMIN']);
            $admin->setIsVerified(true);
            $admin->setPassword($this->passwordHasher->hashPassword($admin, $adminPassword));

            $manager->persist($admin);
        }

        return $users;
    }

    /**
     * @return array<string, Category>
     */
    private function loadCategories(ObjectManager $manager): array
    {
        $definitions = [
            'music' => ['Music', 'Concerts, festivals and live performances.'],
            'tech' => ['Tech', 'Meetups, workshops and conferences for developers.'],
            'sports' => ['Sports', 'Matches, races and recreational sport events.'],
        ];

        $categories = [];
        foreach ($definitions as $slug => [$name, $description]) {
            $category = new Category();
            $category->setName($name);
            $category->setSlug($slug);
            $category->setDescription($description);
            $manager->persist($category);
            $categories[$slug] = $category;
        }

        return $categories;
    }

    /**
     * @return array<string, Venue>
     */
    private function loadVenues(ObjectManager $manager): array
    {
        $definitions = [
            'medina-hall' => ['Medina Concert Hall', '12 Avenue de la Kasbah', 'Tunis', 800],
            'lakeside-stage' => ['Carthage Lakeside Stage', '5 Rue du Lac', 'Tunis', 1200],
            'sousse-centre' => ['Sousse Convention Centre', '20 Boulevard du 14 Janvier', 'Sousse', 600],
            'olive-theatre' => ['Olive Garden Theatre', '3 Place des Orangers', 'Sousse', 400],
            'sfax-hall' => ['Sfax Olympic Hall', "8 Route de l'Aeroport", 'Sfax', 5000],
        ];

        $venues = [];
        foreach ($definitions as $key => [$name, $address, $city, $capacity]) {
            $venue = new Venue();
            $venue->setName($name);
            $venue->setAddress($address);
            $venue->setCity($city);
            $venue->setCapacity($capacity);
            $manager->persist($venue);
            $venues[$key] = $venue;
        }

        return $venues;
    }

    /**
     * @param array<string, Category> $categories
     * @param array<string, Venue>    $venues
     *
     * @return array<string, Event> published upcoming events indexed by slug
     */
    private function loadEvents(ObjectManager $manager, array $categories, array $venues): array
    {
        $events = [];
        $now = new \DateTimeImmutable('now');
        $this->installFixturePosters();

        // 12 published upcoming events (more than one page at 9 per page).
        $publishedUpcoming = [
            ['Web Dev Meetup', 'web-dev-meetup', 'A free evening of talks about modern web development.', 0, 'tech', 'medina-hall', '+5 days', '+5 days 3 hours'],
            ['Morning Yoga in the Park', 'morning-yoga-in-the-park', 'An open-air yoga session for every level.', 0, 'sports', 'lakeside-stage', '+3 days', '+3 days 2 hours'],
            ['Startup Pitch Night', 'startup-pitch-night', 'Local founders pitch new products to a live audience.', 5000, 'tech', 'medina-hall', '+7 days', '+7 days 4 hours'],
            ['Sunday Football Cup', 'sunday-football-cup', 'An amateur football tournament on the Olympic pitch.', 10000, 'sports', 'sfax-hall', '+8 days', '+8 days 8 hours'],
            ['Tunis Jazz Night', 'tunis-jazz-night', 'An evening of jazz with local and visiting musicians.', 25000, 'music', 'medina-hall', '+10 days', '+10 days 4 hours'],
            ['PHP Symfony Day', 'php-symfony-day', 'Workshops and talks about building apps with Symfony.', 30000, 'tech', 'sousse-centre', '+12 days', '+12 days 8 hours'],
            ['Open Source Hack Night', 'open-source-hack-night', 'A free community hack night for open-source projects.', 0, 'tech', 'sfax-hall', '+14 days', '+14 days 6 hours'],
            ['Indie Folk Evening', 'indie-folk-evening', 'A relaxed folk concert in a small theatre.', 15000, 'music', 'olive-theatre', '+15 days', '+15 days 3 hours'],
            ['Coastal Run Series', 'coastal-run-series', 'A 10 kilometre run along the Sousse seafront.', 20000, 'sports', 'sousse-centre', '+18 days', '+18 days 5 hours'],
            ['Cloud Workshop', 'cloud-workshop', 'A hands-on workshop on deploying applications to the cloud.', 40000, 'tech', 'sfax-hall', '+20 days', '+20 days 8 hours'],
            ['Acoustic Coffeehouse', 'acoustic-coffeehouse', 'Unplugged performances in an intimate setting.', 8000, 'music', 'lakeside-stage', '+25 days', '+25 days 3 hours'],
            ['Electronic Beats Festival', 'electronic-beats-festival', 'A full-day electronic music festival.', 55000, 'music', 'sfax-hall', '+30 days', '+31 days'],
        ];

        foreach ($publishedUpcoming as [$title, $slug, $description, $price, $category, $venue, $start, $end]) {
            $event = $this->makeEvent(
                $title,
                $slug,
                $description,
                $price,
                $this->posterFilename($slug, $category),
                $now->modify($start),
                $now->modify($end),
                EventStatus::Published,
                $categories[$category],
                $venues[$venue],
            );
            $manager->persist($event);
            $events[$slug] = $event;
        }

        // Published but already over — must not appear in the public list.
        $manager->persist($this->makeEvent(
            'Last Summer Jazz',
            'last-summer-jazz',
            'A jazz concert that already took place last month.',
            20000,
            $this->posterFilename('last-summer-jazz', 'music'),
            $now->modify('-40 days'),
            $now->modify('-40 days 4 hours'),
            EventStatus::Published,
            $categories['music'],
            $venues['medina-hall'],
        ));

        // Draft — 404 on the public show page, hidden from the list.
        $manager->persist($this->makeEvent(
            'Secret Album Launch',
            'secret-album-launch',
            'A draft event that is not ready for the public catalogue.',
            30000,
            $this->posterFilename('secret-album-launch', 'music'),
            $now->modify('+40 days'),
            $now->modify('+40 days 3 hours'),
            EventStatus::Draft,
            $categories['music'],
            $venues['olive-theatre'],
        ));

        // Cancelled — 404 on the public show page, hidden from the list.
        $manager->persist($this->makeEvent(
            'Cancelled Championship Final',
            'cancelled-championship-final',
            'This championship final has been cancelled.',
            45000,
            $this->posterFilename('cancelled-championship-final', 'sports'),
            $now->modify('+9 days'),
            $now->modify('+9 days 5 hours'),
            EventStatus::Cancelled,
            $categories['sports'],
            $venues['sfax-hall'],
        ));

        return $events;
    }

    /**
     * @param array<string, Event> $events
     *
     * @return array<string, TicketType> Standard tickets indexed by event slug
     */
    private function loadTicketTypes(ObjectManager $manager, array $events): array
    {
        $standardTickets = [];

        foreach ($events as $slug => $event) {
            $standard = new TicketType();
            $standard->setName('Standard');
            $standard->setPrice($event->getPrice());
            $standard->setQuantity($slug === 'tunis-jazz-night' ? 2 : 80);

            $event->addTicketType($standard);
            $manager->persist($standard);
            $standardTickets[$slug] = $standard;
        }

        $vip = new TicketType();
        $vip->setName('VIP');
        $vip->setPrice(60000);
        $vip->setQuantity(20);

        $events['tunis-jazz-night']->addTicketType($vip);
        $manager->persist($vip);

        return $standardTickets;
    }

    /**
     * @param array<string, User>       $users
     * @param array<string, Event>      $events
     * @param array<string, TicketType> $standardTickets
     */
    private function loadReservations(
        ObjectManager $manager,
        array $users,
        array $events,
        array $standardTickets,
    ): void {
        $standard = $standardTickets['tunis-jazz-night'];
        $quantity = 2;

        $item = new ReservationItem();
        $item->setEvent($events['tunis-jazz-night']);
        $item->setTicketType($standard);
        $item->setQuantity($quantity);
        $item->setUnitPrice($standard->getPrice());

        $reservation = new Reservation();
        $reservation->setUser($users['jane.doe@example.com']);
        $reservation->setReference('EVT-JANE24');
        $reservation->setStatus(ReservationStatus::Confirmed);
        $reservation->addItem($item);

        $standard->setSold($quantity);
        $manager->persist($reservation);
    }

    /**
     * Copy the bundled demo posters into the public uploads dir (git-ignored).
     * Safe to run on every load: existing files are overwritten.
     */
    private function installFixturePosters(): void
    {
        $sourceDir = $this->projectDir.'/src/DataFixtures/posters';
        $targetDir = $this->projectDir.'/public/uploads/posters';

        $filesystem = new Filesystem();
        $filesystem->mkdir($targetDir);

        foreach (glob($sourceDir.'/*.jpg') ?: [] as $file) {
            $filesystem->copy($file, $targetDir.'/'.basename($file), true);
        }
    }

    /**
     * The event's own poster when one is bundled, otherwise one from the same
     * category, so the NOT NULL column is filled and no missing file is requested.
     */
    private function posterFilename(string $slug, string $category): string
    {
        $filename = $slug.'.jpg';
        if (is_file($this->projectDir.'/src/DataFixtures/posters/'.$filename)) {
            return $filename;
        }

        return match ($category) {
            'sports' => 'sunday-football-cup.jpg',
            'tech' => 'web-dev-meetup.jpg',
            default => 'tunis-jazz-night.jpg',
        };
    }

    private function makeEvent(
        string $title,
        string $slug,
        string $description,
        int $price,
        string $posterFilename,
        \DateTimeImmutable $startAt,
        \DateTimeImmutable $endAt,
        EventStatus $status,
        Category $category,
        Venue $venue,
    ): Event {
        $event = new Event();
        $event->setTitle($title);
        $event->setSlug($slug);
        $event->setDescription($description);
        $event->setPrice($price);
        $event->setPosterFilename($posterFilename);
        $event->setStartAt($startAt);
        $event->setEndAt($endAt);
        $event->setStatus($status);
        $event->setCategory($category);
        $event->setVenue($venue);

        return $event;
    }
}