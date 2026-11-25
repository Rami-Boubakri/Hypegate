<?php

namespace App\Security\Voter;

use App\Entity\Reservation;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Protects reservation pages and actions against IDOR (Insecure Direct Object Reference).
 *
 * @extends Voter<string, Reservation>
 */
final class ReservationVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string CANCEL = 'CANCEL';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::CANCEL], true)
            && $subject instanceof Reservation;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return match ($attribute) {
            self::VIEW => $this->canView($subject, $user, $token),
            self::CANCEL => $this->canCancel($subject, $user),
            default => false,
        };
    }

    private function canView(Reservation $reservation, User $user, TokenInterface $token): bool
    {
        return $this->isOwner($reservation, $user)
            || \in_array('ROLE_ADMIN', $token->getRoleNames(), true);
    }

    private function canCancel(Reservation $reservation, User $user): bool
    {
        return $this->isOwner($reservation, $user)
            && $reservation->canBeCancelled();
    }

    private function isOwner(Reservation $reservation, User $user): bool
    {
        $owner = $reservation->getUser();
        if ($owner === null) {
            return false;
        }

        // Compare database ids when both entities are persisted so Doctrine
        // proxies or re-fetched User instances match; fall back to object
        // identity for unsaved in-memory entities in unit tests.
        if ($owner->getId() !== null && $user->getId() !== null) {
            return $owner->getId() === $user->getId();
        }

        return $owner === $user;
    }
}