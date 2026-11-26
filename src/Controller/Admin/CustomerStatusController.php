<?php

namespace App\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class CustomerStatusController extends AbstractController
{
    #[Route('/admin/customers/{id}/status', name: 'admin_customer_status', methods: ['POST'])]
    public function __invoke(
        User $customer,
        Request $request,
        EntityManagerInterface $entityManager,
    ): Response {
        $tokenId = 'customer-status-' . $customer->getId();

        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (in_array('ROLE_ADMIN', $customer->getRoles(), true)) {
            throw $this->createAccessDeniedException('Administrator accounts cannot be changed here.');
        }

        $enabled = match ($request->request->getString('enabled')) {
            '1' => true,
            '0' => false,
            default => throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Invalid account status.'),
        };

        $customer->setEnabled($enabled);
        $entityManager->flush();

        $this->addFlash('success', $enabled ? 'Customer account enabled.' : 'Customer account disabled.');

        return $this->redirectToRoute('admin_user_detail', [
            'entityId' => $customer->getId(),
        ], Response::HTTP_SEE_OTHER);
    }
}