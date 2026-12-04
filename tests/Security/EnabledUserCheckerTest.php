<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\EnabledUserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\InMemoryUser;

class EnabledUserCheckerTest extends TestCase
{
    public function testEnabledUserPassesBothChecks(): void
    {
        $checker = new EnabledUserChecker();
        $user = $this->makeUser(true);

        $checker->checkPreAuth($user);
        $checker->checkPostAuth($user);

        $this->addToAssertionCount(1);
    }

    public function testDisabledUserIsRefusedAfterThePasswordIsChecked(): void
    {
        $checker = new EnabledUserChecker();
        $user = $this->makeUser(false);

        // Pre-auth does nothing, so a wrong password is reported the same way for everybody.
        $checker->checkPreAuth($user);

        $this->expectException(DisabledException::class);
        $checker->checkPostAuth($user);
    }

    public function testReEnabledUserPassesAgain(): void
    {
        $checker = new EnabledUserChecker();
        $user = $this->makeUser(false)->setEnabled(true);

        $checker->checkPostAuth($user);

        $this->addToAssertionCount(1);
    }

    public function testOtherUserClassesAreIgnored(): void
    {
        $checker = new EnabledUserChecker();
        $user = new InMemoryUser('someone', 'secret');

        $checker->checkPreAuth($user);
        $checker->checkPostAuth($user);

        $this->addToAssertionCount(1);
    }

    private function makeUser(bool $enabled): User
    {
        return (new User())
            ->setEmail('dana.khelifi@example.com')
            ->setFirstName('Dana')
            ->setLastName('Khelifi')
            ->setPassword('not-a-real-hash')
            ->setEnabled($enabled);
    }
}
