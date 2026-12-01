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
 * reloads everything in this class, including the fake test users.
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
        $tickets = $this->loadTicketTypes($manager, $events);
        $this->loadReservations($manager, $users, $events, $tickets);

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
            ['yasmine.benali@example.com', 'Yasmine', 'Ben Ali', '+216 22 410 118', true],
            ['mehdi.trabelsi@example.com', 'Mehdi', 'Trabelsi', '+216 55 832 904', true],
            ['sarah.khelifi@example.com', 'Sarah', 'Khelifi', '+216 98 304 612', true],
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
            'music' => ['Music', 'Concerts, festivals, jazz evenings and live performances.'],
            'tech' => ['Tech', 'Meetups, security summits, workshops and developer conferences.'],
            'sports' => ['Sports', 'Matches, coastal runs, tournaments and outdoor fitness.'],
            'culture' => ['Arts & Culture', 'Stand-up comedy, theatre nights and open-air cinema screenings.'],
            'gaming' => ['Gaming & Esports', 'LAN tournaments, indie game showcases and community watch parties.'],
            'business' => ['Business', 'Startup forums, pitch nights and founder networking summits.'],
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
            'carthage-amphitheatre' => ['Carthage Roman Amphitheatre', 'Avenue Habib Bourguiba, Carthage', 'Tunis', 7500],
            'sousse-centre' => ['Sousse Convention Centre', '20 Boulevard du 14 Janvier', 'Sousse', 600],
            'olive-theatre' => ['Olive Garden Theatre', '3 Place des Orangers', 'Sousse', 400],
            'sfax-hall' => ['Sfax Olympic Hall', "8 Route de l'Aeroport", 'Sfax', 5000],
            'hammamet-cultural' => ['Hammamet International Cultural Centre', 'Avenue des Nations Unies', 'Hammamet', 1500],
            'monastir-marina' => ['Monastir Marina Arena', 'Port de Plaisance Cap Monastir', 'Monastir', 2200],
            'bizerte-citadel' => ['Bizerte Old Port Pavilion', 'Quai Tarak Ibn Ziad', 'Bizerte', 900],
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

        // 21 published upcoming events (3 full pages at 9 per page).
        $publishedUpcoming = [
            ['Morning Yoga in the Park', 'morning-yoga-in-the-park', 'Start your weekend with a guided open-air sunrise yoga and breathwork session by the lake. Mats welcome, all levels invited.', 0, 'sports', 'lakeside-stage', '+3 days', '+3 days 2 hours'],
            ['Web Dev Meetup', 'web-dev-meetup', 'A free community evening of lightning talks on modern PHP, Symfony AssetMapper, TypeScript, and web performance.', 0, 'tech', 'medina-hall', '+5 days', '+5 days 3 hours'],
            ['Tunis Stand-Up Comedy Night', 'tunis-standup-comedy-night', 'Five of Tunisia’s sharpest stand-up comedians take the stage for two hours of uncensored observational comedy and crowd work.', 18000, 'culture', 'medina-hall', '+6 days', '+6 days 3 hours'],
            ['Startup Pitch Night', 'startup-pitch-night', 'Ten early-stage Tunisian founders pitch live to angel investors, followed by Q&A and open networking.', 5000, 'business', 'medina-hall', '+7 days', '+7 days 4 hours'],
            ['Sunday Football Cup', 'sunday-football-cup', 'An 8-team amateur 7-a-side football tournament under the floodlights with live commentary and trophy ceremony.', 10000, 'sports', 'sfax-hall', '+8 days', '+8 days 8 hours'],
            ['Maghreb CyberSec & CTF Summit', 'maghreb-cybersec-ctf', 'Hands-on offensive security talks, web exploitation labs, and a 6-hour Capture The Flag competition for students and engineers.', 25000, 'tech', 'lakeside-stage', '+9 days', '+9 days 9 hours'],
            ['Tunis Jazz Night', 'tunis-jazz-night', 'An intimate evening of contemporary and Mediterranean jazz featuring local quartets and visiting soloists.', 25000, 'music', 'medina-hall', '+10 days', '+10 days 4 hours'],
            ['Carthage Symphony Gala', 'carthage-symphony-gala', 'A sold-out orchestral gala under the stars at Carthage Amphitheatre performing classical masterpieces and film scores.', 45000, 'music', 'carthage-amphitheatre', '+11 days', '+11 days 3 hours'],
            ['PHP Symfony Day', 'php-symfony-day', 'Full-day conference dedicated to Symfony 7, Doctrine optimization, security architecture, and automated testing.', 30000, 'tech', 'sousse-centre', '+12 days', '+12 days 8 hours'],
            ['Carthage Esports Masters LAN', 'carthage-esports-masters', 'Live regional LAN finals featuring Valorant and Rocket League brackets, caster desk, and community free-play booths.', 15000, 'gaming', 'monastir-marina', '+13 days', '+13 days 10 hours'],
            ['Open Source Hack Night', 'open-source-hack-night', 'Bring your laptop for a free evening of open-source issue triaging, pull requests, and pizza with local maintainers.', 0, 'tech', 'sfax-hall', '+14 days', '+14 days 6 hours'],
            ['Indie Folk Evening', 'indie-folk-evening', 'A warm acoustic folk concert in an open-air olive courtyard with three emerging North African songwriters.', 15000, 'music', 'olive-theatre', '+15 days', '+15 days 3 hours'],
            ['Hammamet Open-Air Cinema', 'hammamet-open-air-cinema', 'Restored Mediterranean indie cinema screening under the stars, preceded by a short director Q&A.', 12000, 'culture', 'hammamet-cultural', '+16 days', '+16 days 3 hours'],
            ['Coastal Run Series', 'coastal-run-series', 'A timed 10 km road race along the Sousse seafront with chip timing, hydration zones, and finisher medals.', 20000, 'sports', 'sousse-centre', '+18 days', '+18 days 5 hours'],
            ['Mediterranean Startup Forum', 'mediterranean-startup-forum', 'Two-track summit bringing together founders, product designers, and VCs from across the Mediterranean.', 35000, 'business', 'sousse-centre', '+19 days', '+19 days 8 hours'],
            ['Cloud Workshop', 'cloud-workshop', 'A practical workshop on containerization, CI/CD pipelines, observability, and zero-downtime cloud deployments.', 40000, 'tech', 'sfax-hall', '+20 days', '+20 days 8 hours'],
            ['Tunis Indie Game Expo', 'tunis-indie-game-expo', 'Playtest unreleased demos from Tunisian indie studios, meet game artists, and vote for the Community Choice Award.', 0, 'gaming', 'medina-hall', '+22 days', '+22 days 7 hours'],
            ['Bizerte Port Sunset Acoustic', 'bizerte-sunset-acoustic', 'Live oud, guitar, and vocal sets overlooking Bizerte’s historic old port as the sun goes down.', 20000, 'music', 'bizerte-citadel', '+24 days', '+24 days 4 hours'],
            ['Acoustic Coffeehouse', 'acoustic-coffeehouse', 'Unplugged singer-songwriter sessions in a relaxed lakeside lounge setting with specialty coffee.', 8000, 'music', 'lakeside-stage', '+25 days', '+25 days 3 hours'],
            ['Monastir Coastal Half-Marathon', 'monastir-half-marathon', 'Scenic 21.1 km race starting and finishing at Monastir Marina, open to competitive runners and first-timers.', 15000, 'sports', 'monastir-marina', '+27 days', '+27 days 5 hours'],
            ['Electronic Beats Festival', 'electronic-beats-festival', 'A full-day electronic music festival with two stages, synchronized light design, and international guest DJs.', 55000, 'music', 'sfax-hall', '+30 days', '+31 days'],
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
     * @return array<string, TicketType> Primary ticket type indexed by event slug
     */
    private function loadTicketTypes(ObjectManager $manager, array $events): array
    {
        $primaryTickets = [];

        foreach ($events as $slug => $event) {
            $standard = new TicketType();
            $standard->setName('Standard');
            $standard->setPrice($event->getPrice());

            // Showcase different stock states across the catalogue:
            // - carthage-symphony-gala: Sold out (0 left)
            // - tunis-standup-comedy-night & maghreb-cybersec-ctf: Almost full (<= 10 left)
            // - tunis-jazz-night: 2 Standard tickets (sold out by EVT-JANE24), VIP still open
            if ($slug === 'carthage-symphony-gala') {
                $standard->setQuantity(50);
                $standard->setSold(50);
            } elseif ($slug === 'tunis-standup-comedy-night') {
                $standard->setQuantity(40);
                $standard->setSold(34);
            } elseif ($slug === 'maghreb-cybersec-ctf') {
                $standard->setQuantity(60);
                $standard->setSold(56);
            } elseif ($slug === 'tunis-jazz-night') {
                $standard->setQuantity(2);
            } else {
                $standard->setQuantity(80);
            }

            $event->addTicketType($standard);
            $manager->persist($standard);
            $primaryTickets[$slug] = $standard;
        }

        // Extra realistic tiers on flagship events
        $extraTiers = [
            ['tunis-jazz-night', 'VIP', 60000, 20, 4],
            ['electronic-beats-festival', 'Early Bird', 45000, 30, 30],
            ['electronic-beats-festival', 'VIP Stage Access', 110000, 25, 8],
            ['electronic-beats-festival', 'Backstage Pass', 180000, 10, 3],
            ['php-symfony-day', 'Student Pass', 15000, 40, 14],
            ['php-symfony-day', 'Workshop + Conference', 55000, 25, 7],
            ['carthage-esports-masters', 'Player Competitor Seat', 30000, 32, 20],
            ['carthage-esports-masters', 'VIP Lounge', 45000, 15, 5],
            ['mediterranean-startup-forum', 'Founder Pass', 65000, 40, 12],
            ['mediterranean-startup-forum', 'Investor VIP', 120000, 15, 4],
            ['bizerte-sunset-acoustic', 'Front Row Terrace', 35000, 20, 6],
        ];

        foreach ($extraTiers as [$slug, $name, $price, $qty, $sold]) {
            if (!isset($events[$slug])) {
                continue;
            }
            $tier = new TicketType();
            $tier->setName($name);
            $tier->setPrice($price);
            $tier->setQuantity($qty);
            $tier->setSold($sold);
            $events[$slug]->addTicketType($tier);
            $manager->persist($tier);
        }

        return $primaryTickets;
    }

    /**
     * @param array<string, User>       $users
     * @param array<string, Event>      $events
     * @param array<string, TicketType> $tickets
     */
    private function loadReservations(
        ObjectManager $manager,
        array $users,
        array $events,
        array $tickets,
    ): void {
        // 1. Original fixture reservation (Jane — Confirmed)
        $this->createReservation($manager, $users['jane.doe@example.com'], 'EVT-JANE24', ReservationStatus::Confirmed, [
            [$events['tunis-jazz-night'], $tickets['tunis-jazz-night'], 2],
        ]);

        // 2. John — Confirmed multi-event reservation (shows multiple QR codes on one order!)
        $this->createReservation($manager, $users['john.doe@example.com'], 'EVT-JOHN01', ReservationStatus::Confirmed, [
            [$events['php-symfony-day'], $tickets['php-symfony-day'], 1],
            [$events['startup-pitch-night'], $tickets['startup-pitch-night'], 2],
        ]);

        // 3. Alice — Confirmed festival tickets
        $this->createReservation($manager, $users['alice.smith@example.com'], 'EVT-ALIC02', ReservationStatus::Confirmed, [
            [$events['electronic-beats-festival'], $tickets['electronic-beats-festival'], 2],
        ]);

        // 4. Yasmine — Confirmed comedy + cinema
        $this->createReservation($manager, $users['yasmine.benali@example.com'], 'EVT-YASM03', ReservationStatus::Confirmed, [
            [$events['hammamet-open-air-cinema'], $tickets['hammamet-open-air-cinema'], 3],
        ]);

        // 5. Mehdi — Confirmed Esports LAN
        $this->createReservation($manager, $users['mehdi.trabelsi@example.com'], 'EVT-MEHD04', ReservationStatus::Confirmed, [
            [$events['carthage-esports-masters'], $tickets['carthage-esports-masters'], 2],
        ]);

        // 6. Sarah — Cancelled reservation (shows cancelled state in Admin & My tickets)
        $this->createReservation($manager, $users['sarah.khelifi@example.com'], 'EVT-SARA05', ReservationStatus::Cancelled, [
            [$events['coastal-run-series'], $tickets['coastal-run-series'], 1],
        ], incrementSold: false);
    }

    /**
     * @param list<array{Event, TicketType, int}> $lines
     */
    private function createReservation(
        ObjectManager $manager,
        User $user,
        string $reference,
        ReservationStatus $status,
        array $lines,
        bool $incrementSold = true,
    ): void {
        $reservation = new Reservation();
        $reservation->setUser($user);
        $reservation->setReference($reference);
        $reservation->setStatus($status);

        foreach ($lines as [$event, $ticketType, $quantity]) {
            $item = new ReservationItem();
            $item->setEvent($event);
            $item->setTicketType($ticketType);
            $item->setQuantity($quantity);
            $item->setUnitPrice($ticketType->getPrice());
            $reservation->addItem($item);

            if ($incrementSold) {
                $ticketType->setSold($ticketType->getSold() + $quantity);
            }
        }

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
     * The event's own poster when one is bundled, otherwise a matching category poster.
     */
    private function posterFilename(string $slug, string $category): string
    {
        $filename = $slug.'.jpg';
        if (is_file($this->projectDir.'/src/DataFixtures/posters/'.$filename)) {
            return $filename;
        }

        return match ($category) {
            'sports' => 'sunday-football-cup.jpg',
            'tech', 'gaming' => 'web-dev-meetup.jpg',
            'business' => 'startup-pitch-night.jpg',
            'culture' => 'indie-folk-evening.jpg',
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