<?php

namespace App\Controller;

use App\Entity\Reservation;
use App\Entity\User;
use App\Enum\ReservationStatus;
use App\Repository\ReservationRepository;
use App\Security\Voter\ReservationVoter;
use App\Service\TicketQrGenerator;
use App\Service\TicketStockService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/reservations')]
final class ReservationController extends AbstractController
{
    #[Route('', name: 'app_reservation_index', methods: ['GET'])]
    public function index(ReservationRepository $reservationRepository): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('reservation/index.html.twig', [
            // Always filtered by the logged-in user: no id in the URL to tamper with.
            'reservations' => $reservationRepository->findForUser($user),
        ]);
    }

    #[Route('/{reference}', name: 'app_reservation_show', methods: ['GET'], requirements: ['reference' => '[A-Za-z0-9-]+'])]
    public function show(
        string $reference,
        ReservationRepository $reservationRepository,
        TicketQrGenerator $ticketQrGenerator,
    ): Response {
        $reservation = $this->findViewableReservationOr404($reference, $reservationRepository);

        $qrCodes = [];
        if ($reservation->getStatus() === ReservationStatus::Confirmed) {
            foreach ($reservation->getItems() as $item) {
                $qrCodes[$item->getTicketCode()] = $ticketQrGenerator->generateDataUri($item->getTicketCode());
            }
        }

        return $this->render('reservation/show.html.twig', [
            'reservation' => $reservation,
            'qrCodes' => $qrCodes,
        ]);
    }

    #[Route('/{reference}/cancel', name: 'app_reservation_cancel', methods: ['POST'], requirements: ['reference' => '[A-Za-z0-9-]+'])]
    public function cancel(
        string $reference,
        Request $request,
        ReservationRepository $reservationRepository,
        TicketStockService $ticketStock,
    ): Response {
        $reservation = $this->findViewableReservationOr404($reference, $reservationRepository);

        if (!$this->isCsrfTokenValid('cancel_reservation_'.$reservation->getReference(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->denyAccessUnlessGranted(ReservationVoter::CANCEL, $reservation);

        // Status -> Cancelled and the tickets go back on sale, in one locked transaction.
        $ticketStock->cancel($reservation);

        $this->addFlash('success', sprintf('Reservation %s has been cancelled. Its tickets have been released.', $reservation->getReference()));

        return $this->redirectToRoute('app_reservation_show', [
            'reference' => $reservation->getReference(),
        ]);
    }

    /**
     * Returns 404 both when the reference does not exist and when another user
     * tries to open it, so callers cannot probe whether a reference exists.
     */
    private function findViewableReservationOr404(string $reference, ReservationRepository $reservationRepository): Reservation
    {
        $reservation = $reservationRepository->findOneByReferenceWithItems($reference);
        if (!$reservation || !$this->isGranted(ReservationVoter::VIEW, $reservation)) {
            throw $this->createNotFoundException('Reservation not found.');
        }

        return $reservation;
    }
}