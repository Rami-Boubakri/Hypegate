<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Functional tests for ProfileController: view, edit, change password
 * (including a wrong current password) and access control.
 */
class ProfileControllerTest extends WebTestCase
{
    private const string PASSWORD = 'Hypegate#Test2026!';
    private const string NEW_PASSWORD = 'Brand#NewPass2026!Zq';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private UserPasswordHasherInterface $hasher;
    private User $john;
    private User $unverifiedBob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe', true, '+216 20 123 456');
        $this->unverifiedBob = $this->makeUser('bob.martin@example.com', 'Bob', 'Martin', false);
        $this->em->persist($this->john);
        $this->em->persist($this->unverifiedBob);
        $this->em->flush();
    }

    public function testAnonymousUserIsRedirectedToLoginOnEveryProfilePage(): void
    {
        foreach (['/profile', '/profile/edit', '/profile/change-password'] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseRedirects('/login', null, 'Anonymous GET '.$path);
        }

        $this->client->request('POST', '/profile/edit', ['profile_form' => ['firstName' => 'Hacker']]);
        $this->assertResponseRedirects('/login');
    }

    public function testProfilePageShowsTheUsersOwnDetails(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/profile');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'My profile');
        $text = $crawler->filter('dl')->text();
        $this->assertStringContainsString('John', $text);
        $this->assertStringContainsString('Doe', $text);
        $this->assertStringContainsString('john.doe@example.com', $text);
        $this->assertStringContainsString('+216 20 123 456', $text);
        $this->assertSelectorTextContains('.badge', 'Verified');
        $this->assertSelectorNotExists('form[action="/verify/resend"]');
        $this->assertSelectorExists('a[href="/profile/edit"]');
        $this->assertSelectorExists('a[href="/profile/change-password"]');
        $this->assertStringNotContainsString('Bob', $crawler->text());
    }

    public function testUnverifiedUserSeesResendVerificationOnProfile(): void
    {
        $this->client->loginUser($this->unverifiedBob);
        $crawler = $this->client->request('GET', '/profile');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.badge', 'Not verified');
        $this->assertSelectorExists('form[action="/verify/resend"]');
        $this->assertStringContainsString('Not set', $crawler->filter('dl')->text());
    }

    public function testEditFormIsPrefilledAndSavesChanges(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/profile/edit');

        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Save changes')->form();
        $this->assertSame('John', $form['profile_form[firstName]']->getValue());
        $this->assertSame('Doe', $form['profile_form[lastName]']->getValue());
        $this->assertSame('+216 20 123 456', $form['profile_form[phone]']->getValue());
        // The email is not editable here.
        $this->assertCount(0, $crawler->filter('input[name="profile_form[email]"]'));

        $form['profile_form[firstName]'] = 'Johnny';
        $form['profile_form[lastName]'] = 'Smith';
        $form['profile_form[phone]'] = '';
        $this->client->submit($form);

        $this->assertResponseRedirects('/profile');
        $profile = $this->client->followRedirect();
        $this->assertStringContainsString('Your profile has been updated.', $profile->text());
        $this->assertStringContainsString('Johnny', $profile->filter('dl')->text());
        $this->assertStringContainsString('Not set', $profile->filter('dl')->text());

        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertSame('Johnny', $saved->getFirstName());
        $this->assertSame('Smith', $saved->getLastName());
        $this->assertSame('john.doe@example.com', $saved->getEmail());
    }

    public function testEditRejectsBlankNamesAndInvalidPhoneWithoutSaving(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/profile/edit');

        $form = $crawler->selectButton('Save changes')->form();
        $form['profile_form[firstName]'] = '';
        $form['profile_form[lastName]'] = str_repeat('x', 101);
        $form['profile_form[phone]'] = 'call me maybe';
        $result = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('This value should not be blank.', $result->text());
        $this->assertStringContainsString('This value is too long.', $result->text());
        $this->assertStringContainsString('Enter a valid phone number.', $result->text());

        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertSame('John', $saved->getFirstName());
        $this->assertSame('Doe', $saved->getLastName());
        $this->assertSame('+216 20 123 456', $saved->getPhone());
    }

    public function testChangePasswordWithCorrectCurrentPasswordSavesNewHash(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/profile/change-password');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[data-controller="password-visibility"]');

        $this->client->submit($crawler->selectButton('Change password')->form([
            'change_password_form[currentPassword]' => self::PASSWORD,
            'change_password_form[newPassword][first]' => self::NEW_PASSWORD,
            'change_password_form[newPassword][second]' => self::NEW_PASSWORD,
        ]));

        $this->assertResponseRedirects('/profile');
        $this->assertStringContainsString('Your password has been changed.', $this->client->followRedirect()->text());

        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertTrue($this->hasher->isPasswordValid($saved, self::NEW_PASSWORD));
        $this->assertFalse($this->hasher->isPasswordValid($saved, self::PASSWORD));
    }

    public function testChangePasswordWithWrongCurrentPasswordIsRejected(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/profile/change-password');

        $result = $this->client->submit($crawler->selectButton('Change password')->form([
            'change_password_form[currentPassword]' => 'Totally#Wrong2026!',
            'change_password_form[newPassword][first]' => self::NEW_PASSWORD,
            'change_password_form[newPassword][second]' => self::NEW_PASSWORD,
        ]));

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Your current password is incorrect.', $result->text());
        $this->assertPasswordUnchanged();
    }

    public function testChangePasswordRejectsMismatchWeakAndUnchangedPasswords(): void
    {
        $this->client->loginUser($this->john);

        $cases = [
            'The passwords do not match.' => [self::PASSWORD, self::NEW_PASSWORD, 'Another#Pass2026!Zq'],
            'This value is too short.' => [self::PASSWORD, 'Sh0rt#pw', 'Sh0rt#pw'],
            'The password strength is too low.' => [self::PASSWORD, 'aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaa'],
            'Your new password must be different from your current password.' => [self::PASSWORD, self::PASSWORD, self::PASSWORD],
        ];

        foreach ($cases as $expected => [$current, $first, $second]) {
            $crawler = $this->client->request('GET', '/profile/change-password');
            $result = $this->client->submit($crawler->selectButton('Change password')->form([
                'change_password_form[currentPassword]' => $current,
                'change_password_form[newPassword][first]' => $first,
                'change_password_form[newPassword][second]' => $second,
            ]));

            $this->assertResponseStatusCodeSame(422, $expected);
            $this->assertStringContainsString($expected, $result->text());
        }

        $this->assertPasswordUnchanged();
    }

    private function assertPasswordUnchanged(): void
    {
        $this->em->clear();
        $saved = $this->em->getRepository(User::class)->find($this->john->getId());
        $this->assertTrue($this->hasher->isPasswordValid($saved, self::PASSWORD));
    }

    private function makeUser(string $email, string $firstName, string $lastName, bool $verified, ?string $phone = null): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPhone($phone)
            ->setIsVerified($verified);

        return $user->setPassword($this->hasher->hashPassword($user, self::PASSWORD));
    }
}
