<?php

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /admin/customers/{id}/status: the action behind the Disable/Enable
 * button. The confirm modal markup is covered by CustomerStatusControllerTest.
 */
class CustomerStatusActionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $otherAdmin;
    private User $john;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->admin = $this->makeUser('admin@example.com', 'Admin', 'User', ['ROLE_ADMIN']);
        $this->otherAdmin = $this->makeUser('other.admin@example.com', 'Other', 'Admin', ['ROLE_ADMIN']);
        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe', []);
        foreach ([$this->admin, $this->otherAdmin, $this->john] as $user) {
            $this->em->persist($user);
        }
        $this->em->flush();

        $this->client->loginUser($this->admin);
    }

    public function testAdminCanDisableThenEnableACustomer(): void
    {
        $this->postStatus($this->john, '0');
        $this->assertResponseRedirects('/admin/user/'.$this->john->getId());
        $this->assertFalse($this->reload($this->john)->isEnabled());
        $detail = $this->client->followRedirect();
        $this->assertStringContainsString('Customer account disabled.', $detail->filter('.alert-success, .alert')->text());
        $this->assertSame('Enable this account?', $detail->filter('form[action$="/status"]')->attr('data-confirm-title-value'));

        $this->postStatus($this->john, '1');
        $this->assertResponseRedirects('/admin/user/'.$this->john->getId());
        $this->assertTrue($this->reload($this->john)->isEnabled());
        $this->assertStringContainsString('Customer account enabled.', $this->client->followRedirect()->filter('.alert-success, .alert')->text());
    }

    public function testStatusChangeUsesASeeOtherRedirect(): void
    {
        $this->postStatus($this->john, '0');

        $this->assertSame(303, $this->client->getResponse()->getStatusCode());
    }

    public function testInvalidCsrfTokenIsRefusedAndNothingChanges(): void
    {
        $this->client->request('POST', $this->url($this->john), ['enabled' => '0', '_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', $this->url($this->john), ['enabled' => '0']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertTrue($this->reload($this->john)->isEnabled());
    }

    public function testTokenOfAnotherCustomerIsNotAccepted(): void
    {
        $this->em->persist($jane = $this->makeUser('jane.doe@example.com', 'Jane', 'Doe', []));
        $this->em->flush();

        $janesToken = $this->tokenFromDetailPage($jane);
        $this->client->request('POST', $this->url($this->john), ['enabled' => '0', '_token' => $janesToken]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->reload($this->john)->isEnabled());
    }

    public function testAdministratorAccountsCannotBeDisabledHere(): void
    {
        // Even with a valid token for that account (the same rule stops an
        // administrator from locking themselves out).
        $this->postStatus($this->otherAdmin, '0');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->reload($this->otherAdmin)->isEnabled());
    }

    public function testInvalidStatusValueIsABadRequest(): void
    {
        foreach (['', '2', 'true', 'yes'] as $value) {
            $this->postStatus($this->john, $value);
            $this->assertResponseStatusCodeSame(400, 'enabled='.$value);
        }

        $this->assertTrue($this->reload($this->john)->isEnabled());
    }

    public function testOnlyPostIsAllowedAndUnknownCustomerIs404(): void
    {
        $this->client->request('GET', $this->url($this->john));
        $this->assertResponseStatusCodeSame(405);

        $this->client->request('POST', '/admin/customers/999999/status', ['enabled' => '0', '_token' => 'x']);
        $this->assertResponseStatusCodeSame(404);
    }

    private function postStatus(User $customer, string $enabled): void
    {
        $isAdmin = \in_array('ROLE_ADMIN', $customer->getRoles(), true);
        if ($isAdmin) {
            // The detail page shows no Disable button for administrators, so
            // borrow a valid token while the account is briefly a customer.
            $this->changeRoles($customer, []);
        }
        $token = $this->tokenFromDetailPage($customer);
        if ($isAdmin) {
            $this->changeRoles($customer, ['ROLE_ADMIN']);
        }

        $this->client->request('POST', $this->url($customer), ['enabled' => $enabled, '_token' => $token]);
    }

    /**
     * @param list<string> $roles
     */
    private function changeRoles(User $user, array $roles): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE `user` SET roles = ? WHERE id = ?',
            [json_encode($roles), $user->getId()],
        );
        $this->em->clear();
    }

    private function tokenFromDetailPage(User $customer): string
    {
        $crawler = $this->client->request('GET', '/admin/user/'.$customer->getId());
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('form[action$="/status"] input[name="_token"]')->attr('value');
    }

    private function url(User $customer): string
    {
        return '/admin/customers/'.$customer->getId().'/status';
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
