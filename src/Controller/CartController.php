<?php

namespace App\Controller;

use App\Entity\User;
use App\Exception\CheckoutException;
use App\Repository\TicketTypeRepository;
use App\Service\CartService;
use App\Service\CheckoutService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/cart')]
final class CartController extends AbstractController
{
    public function __construct(private readonly CartService $cart)
    {
    }

    #[Route('', name: 'app_cart_index', methods: ['GET'])]
    public function index(): Response
    {
        $items = $this->cart->getItems();

        return $this->render('cart/index.html.twig', [
            'items' => $items,
            'total' => array_sum(array_column($items, 'subtotal')),
            'maxQuantity' => CartService::MAX_QUANTITY,
        ]);
    }

    #[Route('/add/{id}', name: 'app_cart_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function add(int $id, Request $request, TicketTypeRepository $ticketTypeRepository): Response
    {
        // {id} is a ticket type id. Only ticket types of published events that
        // have not ended can be added. Draft, cancelled, past and unknown ids
        // all get the same 404.
        $ticketType = $ticketTypeRepository->findBookableById($id);
        if (!$ticketType) {
            throw $this->createNotFoundException('Ticket type not found.');
        }
        $event = $ticketType->getEvent();

        $this->denyUnlessValidToken('cart_add_'.$id, $request);

        $quantity = $this->parseQuantity($request);
        if ($quantity === null) {
            $this->addFlash('error', sprintf('Quantity must be a whole number between 1 and %d.', CartService::MAX_QUANTITY));

            return $this->redirectToRoute('app_event_show', ['slug' => $event->getSlug()]);
        }

        if ($ticketType->isSoldOut()) {
            $this->addFlash('error', sprintf('"%s" tickets for "%s" are sold out.', $ticketType->getName(), $event->getTitle()));

            return $this->redirectToRoute('app_event_show', ['slug' => $event->getSlug()]);
        }

        $ticketsLeft = $ticketType->getTicketsLeft();
        $inCart = $this->cart->getQuantities()[$id] ?? 0;
        if (min($inCart + $quantity, CartService::MAX_QUANTITY) > $ticketsLeft) {
            $this->addFlash('error', sprintf(
                'Only %d "%s" ticket(s) left for "%s".',
                $ticketsLeft,
                $ticketType->getName(),
                $event->getTitle(),
            ));

            return $this->redirectToRoute('app_event_show', ['slug' => $event->getSlug()]);
        }

        $newQuantity = $this->cart->add($ticketType, $quantity);
        if ($newQuantity === CartService::MAX_QUANTITY) {
            $this->addFlash('warning', sprintf('You can book at most %d tickets per ticket type.', CartService::MAX_QUANTITY));
        }
        $this->addFlash('success', sprintf('"%s" (%s) added to your cart.', $event->getTitle(), $ticketType->getName()));

        return $this->redirectToRoute('app_cart_index');
    }

    #[Route('/update/{id}', name: 'app_cart_update', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request, TicketTypeRepository $ticketTypeRepository): Response
    {
        $this->denyUnlessValidToken('cart_update_'.$id, $request);

        $quantity = $this->parseQuantity($request);
        if ($quantity === null) {
            $this->addFlash('error', sprintf('Quantity must be a whole number between 1 and %d.', CartService::MAX_QUANTITY));

            return $this->redirectToRoute('app_cart_index');
        }

        $ticketType = $ticketTypeRepository->find($id);
        if ($ticketType !== null) {
            $ticketsLeft = $ticketType->getTicketsLeft();
            if ($ticketsLeft === 0) {
                $this->addFlash('error', sprintf(
                    '"%s" tickets for "%s" are sold out.',
                    $ticketType->getName(),
                    $ticketType->getEvent()->getTitle(),
                ));

                return $this->redirectToRoute('app_cart_index');
            }
            if ($quantity > $ticketsLeft) {
                $this->addFlash('error', sprintf(
                    'Only %d "%s" ticket(s) left for "%s".',
                    $ticketsLeft,
                    $ticketType->getName(),
                    $ticketType->getEvent()->getTitle(),
                ));

                return $this->redirectToRoute('app_cart_index');
            }
        }

        if (!$this->cart->setQuantity($id, $quantity)) {
            $this->addFlash('error', 'This ticket is not in your cart.');
        } else {
            $this->addFlash('success', 'Quantity updated.');
        }

        return $this->redirectToRoute('app_cart_index');
    }

    #[Route('/remove/{id}', name: 'app_cart_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function remove(int $id, Request $request): Response
    {
        $this->denyUnlessValidToken('cart_remove_'.$id, $request);

        if ($this->cart->remove($id)) {
            $this->addFlash('success', 'Ticket removed from your cart.');
        } else {
            $this->addFlash('error', 'This ticket is not in your cart.');
        }

        return $this->redirectToRoute('app_cart_index');
    }

    #[Route('/clear', name: 'app_cart_clear', methods: ['POST'])]
    public function clear(Request $request): Response
    {
        $this->denyUnlessValidToken('cart_clear', $request);

        $this->cart->clear();
        $this->addFlash('success', 'Your cart is now empty.');

        return $this->redirectToRoute('app_cart_index');
    }

    #[Route('/checkout', name: 'app_cart_checkout', methods: ['POST'])]
    public function checkout(Request $request, CheckoutService $checkoutService): Response
    {
        $this->denyUnlessValidToken('cart_checkout', $request);

        /** @var User $user */
        $user = $this->getUser();

        // Only users who confirmed their email address can book.
        if (!$user->isVerified()) {
            $this->addFlash('error', 'Please verify your email address before booking. You can resend the confirmation email from your profile.');

            return $this->redirectToRoute('app_cart_index');
        }

        try {
            $reservation = $checkoutService->checkout($user, $this->cart->getQuantities());
        } catch (CheckoutException $e) {
            // Sold out, ticket no longer available or empty cart: nothing was
            // saved and the cart is kept so the user can fix it.
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_cart_index');
        }

        $this->cart->clear();
        $this->addFlash('success', sprintf('Reservation %s confirmed.', $reservation->getReference()));

        return $this->redirectToRoute('app_reservation_index');
    }

    /**
     * CSRF protection: every form that changes the cart sends a token tied
     * to the action and the ticket type id. A forged request from another site
     * cannot know it, so it gets a 403.
     */
    private function denyUnlessValidToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Returns the quantity as an int from 1 to MAX_QUANTITY, or null if it is
     * missing, not a whole number, or out of range (0, -1, "abc", 999...).
     */
    private function parseQuantity(Request $request): ?int
    {
        $quantity = filter_var($request->request->get('quantity'), \FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => CartService::MAX_QUANTITY],
        ]);

        return $quantity === false ? null : $quantity;
    }
}