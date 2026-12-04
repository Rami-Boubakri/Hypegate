<?php

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Admin customer detail: Disable/Enable uses the themed confirm modal.
 */
class CustomerStatusControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $john;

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
            ->setIsVerified(true);

        $this->em->persist($this->admin);
        $this->em->persist($this->john);
        $this->em->flush();
    }

    public function testCustomerDetailDisableFormUsesConfirmController(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$this->john->getId());
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[action="/admin/customers/%d/status"]', $this->john->getId()));
        $this->assertCount(1, $form);
        $this->assertSame('confirm', $form->attr('data-controller'));
        $this->assertSame('submit->confirm#ask', $form->attr('data-action'));
        $this->assertSame('Disable this account?', $form->attr('data-confirm-title-value'));
        $this->assertSame('Yes, disable', $form->attr('data-confirm-confirm-label-value'));
        $this->assertSame('0', $form->filter('input[name="enabled"]')->attr('value'));

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertMatchesRegularExpression('/["\']admin["\']/', $html);
        $this->assertStringContainsString('confirm_controller', $html);
    }

    public function testDisabledCustomerDetailEnableFormUsesConfirmController(): void
    {
        $this->john->setEnabled(false);
        $this->em->flush();

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$this->john->getId());
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[action="/admin/customers/%d/status"]', $this->john->getId()));
        $this->assertCount(1, $form);
        $this->assertSame('Enable this account?', $form->attr('data-confirm-title-value'));
        $this->assertSame('Yes, enable', $form->attr('data-confirm-confirm-label-value'));
        $this->assertSame('1', $form->filter('input[name="enabled"]')->attr('value'));
    }
}