<?php

namespace App\Tests\Controller\Admin;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Saving an event in EasyAdmin without uploading a new poster used to end in a
 * 500 when the current poster file was missing on disk (EasyAdmin passed null
 * to Event::setPosterFilename()). The stored filename is now kept.
 */
class EventPosterEditTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Event $concert;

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
        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
        $start = new \DateTimeImmutable('+10 days');
        $this->concert = (new Event())
            ->setTitle('Tunis Jazz Night')
            ->setSlug('tunis-jazz-night')
            ->setDescription('A fake event for tests.')
            ->setPrice(25000)
            // This file does not exist in public/uploads/posters.
            ->setPosterFilename('missing-poster-for-tests.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);

        foreach ([$admin, $category, $venue, $this->concert] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->client->loginUser($admin);
    }

    public function testEventWithAMissingPosterFileCanBeSavedWithoutANewUpload(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Save changes')->form();
        $form['Event[title]'] = 'Tunis Jazz Night (new date)';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->em->clear();
        $event = $this->em->getRepository(Event::class)->find($this->concert->getId());
        $this->assertSame('Tunis Jazz Night (new date)', $event->getTitle());
        $this->assertSame('missing-poster-for-tests.jpg', $event->getPosterFilename());
    }

    public function testValidationErrorsStillShowInsteadOfA500(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/'.$this->concert->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Event[slug]'] = 'Not A Valid Slug';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Use only lowercase letters, numbers, and hyphens in the slug.', $result->text());
    }

    public function testNewEventStillNeedsAPoster(): void
    {
        $crawler = $this->client->request('GET', '/admin/event/new');
        $form = $crawler->selectButton('Create')->form();
        $form['Event[title]'] = 'Poster-less event';
        $form['Event[slug]'] = 'poster-less-event';
        $form['Event[description]'] = 'A fake event for tests.';
        $form['Event[price]'] = '10000';
        $form['Event[startAt]'] = (new \DateTimeImmutable('+20 days'))->format('Y-m-d\TH:i');
        $form['Event[endAt]'] = (new \DateTimeImmutable('+20 days 3 hours'))->format('Y-m-d\TH:i');
        $form['Event[category]'] = (string) $this->concert->getCategory()->getId();
        $form['Event[venue]'] = (string) $this->concert->getVenue()->getId();
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Please upload a poster.', $result->text());
        $this->assertNull($this->em->getRepository(Event::class)->findOneBy(['slug' => 'poster-less-event']));
    }

    public function testSetterIgnoresNullAndEmptyButAcceptsANewFilename(): void
    {
        $event = (new Event())->setPosterFilename('first.jpg');

        $event->setPosterFilename(null);
        $this->assertSame('first.jpg', $event->getPosterFilename());

        $event->setPosterFilename('');
        $this->assertSame('first.jpg', $event->getPosterFilename());

        $event->setPosterFilename('second.webp');
        $this->assertSame('second.webp', $event->getPosterFilename());

        $this->assertNull((new Event())->setPosterFilename(null)->getPosterFilename());
    }
}
