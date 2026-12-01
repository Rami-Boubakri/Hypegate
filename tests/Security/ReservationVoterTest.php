<?php

namespace App\Tests\Security;

use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\User;
use App\Enum\ReservationStatus;
use App\Security\Voter\ReservationVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class ReservationVoterTest extends TestCase
{
    private ReservationVoter $voter;

    protected function setUp(): void
    {
        $this->voter = new ReservationVoter();
    }

    public function testOwnerCanViewAndCancelUpcomingConfirmedReservation(): void
    {
        $owner = $this->makeUser('john@example.com', 10);
        $reservation = $this->makeReservation($owner, ReservationStatus::Confirmed, '+5 days');
        $token = $this->tokenFor($owner);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $reservation, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $reservation, [ReservationVoter::CANCEL]));
    }

    public function testOwnerMatchWorksAcrossDistinctInstancesWithSameId(): void
    {
        $persistedOwner = $this->makeUser('john@example.com', 42);
        $reloadedUser = $this->makeUser('john@example.com', 42);
        $reservation = $this->makeReservation($persistedOwner, ReservationStatus::Confirmed, '+5 days');

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->tokenFor($reloadedUser), $reservation, [ReservationVoter::VIEW]));
    }

    public function testOtherUserCannotViewOrCancel(): void
    {
        $jane = $this->makeUser('jane@example.com', 1);
        $john = $this->makeUser('john@example.com', 2);
        $reservation = $this->makeReservation($jane, ReservationStatus::Confirmed, '+5 days');
        $johnToken = $this->tokenFor($john);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($johnToken, $reservation, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($johnToken, $reservation, [ReservationVoter::CANCEL]));
    }

    public function testAdminCanViewButCannotCancelOthersReservation(): void
    {
        $jane = $this->makeUser('jane@example.com', 1);
        $admin = $this->makeUser('admin@example.com', 99, ['ROLE_ADMIN']);
        $reservation = $this->makeReservation($jane, ReservationStatus::Confirmed, '+5 days');
        $adminToken = $this->tokenFor($admin);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($adminToken, $reservation, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($adminToken, $reservation, [ReservationVoter::CANCEL]));
    }

    public function testAnonymousUserIsDenied(): void
    {
        $jane = $this->makeUser('jane@example.com', 1);
        $reservation = $this->makeReservation($jane, ReservationStatus::Confirmed, '+5 days');
        $anonToken = new NullToken();

        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($anonToken, $reservation, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($anonToken, $reservation, [ReservationVoter::CANCEL]));
    }

    public function testCancelledOrPendingReservationCannotBeCancelled(): void
    {
        $owner = $this->makeUser('john@example.com', 10);
        $token = $this->tokenFor($owner);

        $cancelled = $this->makeReservation($owner, ReservationStatus::Cancelled, '+5 days');
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $cancelled, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($token, $cancelled, [ReservationVoter::CANCEL]));

        $pending = $this->makeReservation($owner, ReservationStatus::Pending, '+5 days');
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $pending, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($token, $pending, [ReservationVoter::CANCEL]));
    }

    public function testReservationWithStartedEventCannotBeCancelled(): void
    {
        $owner = $this->makeUser('john@example.com', 10);
        $token = $this->tokenFor($owner);

        $pastReservation = $this->makeReservation($owner, ReservationStatus::Confirmed, '-1 hour');
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $pastReservation, [ReservationVoter::VIEW]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($token, $pastReservation, [ReservationVoter::CANCEL]));
    }

    public function testUnsupportedAttributeOrSubjectAbstains(): void
    {
        $owner = $this->makeUser('john@example.com', 10);
        $token = $this->tokenFor($owner);
        $reservation = $this->makeReservation($owner, ReservationStatus::Confirmed, '+5 days');

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, $reservation, ['EDIT']));
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, new Event(), [ReservationVoter::VIEW]));
    }

    /**
     * @param list<string> $roles
     */
    private function makeUser(string $email, int $id, array $roles = []): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setFirstName('Test')
            ->setLastName('User')
            ->setPassword('not-a-real-hash')
            ->setRoles($roles)
            ->setIsVerified(true);

        $prop = new \ReflectionProperty(User::class, 'id');
        $prop->setValue($user, $id);

        return $user;
    }

    private function makeReservation(User $owner, ReservationStatus $status, string $startModifier): Reservation
    {
        $event = (new Event())->setStartAt(new \DateTimeImmutable($startModifier));
        $item = (new ReservationItem())
            ->setEvent($event)
            ->setQuantity(2)
            ->setUnitPrice(25000);

        return (new Reservation())
            ->setUser($owner)
            ->setReference('EVT-TEST99')
            ->setStatus($status)
            ->addItem($item);
    }

    private function tokenFor(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}