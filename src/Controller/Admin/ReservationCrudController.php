<?php

namespace App\Controller\Admin;

use App\Entity\Reservation;
use App\Enum\ReservationStatus;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class ReservationCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Reservation::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Reservation')
            ->setEntityLabelInPlural('Reservations')
            ->setSearchFields(['reference', 'user.email'])
            ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC'])
            ->showEntityActionsInlined();
    }

    public function configureActions(Actions $actions): Actions
    {
        $cancelAction = Action::new('cancelReservation', 'Cancel reservation', 'fa fa-ban')
            ->linkToCrudAction('cancelReservation')
            ->setTemplatePath('admin/reservation/cancel_action.html.twig')
            ->asDangerAction()
            ->displayIf(static fn (Reservation $reservation): bool => $reservation->getStatus() === ReservationStatus::Confirmed);

        return $actions
            ->disable(Action::NEW, Action::DELETE, Action::BATCH_DELETE, Action::SAVE_AND_ADD_ANOTHER)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $cancelAction)
            ->add(Crud::PAGE_DETAIL, $cancelAction);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('status')->setChoices(ReservationStatus::cases()))
            ->add(DateTimeFilter::new('createdAt'));
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnDetail();
        yield TextField::new('reference')
            ->setFormTypeOption('disabled', true);
        yield TextField::new('user.email', 'User')->hideOnForm();
        yield ChoiceField::new('status')
            ->renderAsBadges([
                ReservationStatus::Pending->value => 'warning',
                ReservationStatus::Confirmed->value => 'success',
                ReservationStatus::Cancelled->value => 'danger',
            ]);
        yield IntegerField::new('ticketCount', 'Tickets')->hideOnForm();
        yield IntegerField::new('totalAmount', 'Total')
            ->setFormTypeOption('disabled', true)
            ->formatValue(static function (?int $value): string {
                if ($value === null) {
                    return '';
                }

                return $value === 0 ? 'Free' : number_format($value / 1000, 3, '.', ' ').' TND';
            });
        yield DateTimeField::new('createdAt')->hideOnForm();
        yield CollectionField::new('items', 'Booked items')
            ->onlyOnDetail()
            ->setTemplatePath('admin/reservation/items.html.twig');
    }

    public function createEditFormBuilder(
        EntityDto $entityDto,
        KeyValueStore $formOptions,
        AdminContext $context,
    ): FormBuilderInterface {
        $reservation = $entityDto->getInstance();
        $originalStatus = $reservation instanceof Reservation ? $reservation->getStatus() : null;

        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $connection = $this->entityManager->getConnection();

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $formEvent) use ($originalStatus, $connection): void {
            $form = $formEvent->getForm();
            $entity = $form->getData();
            if (!$entity instanceof Reservation || !$originalStatus instanceof ReservationStatus) {
                return;
            }

            $newStatus = $entity->getStatus();
            if ($newStatus === $originalStatus) {
                return;
            }

            $statusField = $form->get('status');

            // Disallow reactivating a cancelled reservation: its seats were freed on cancellation
            // and may already have been sold to other customers.
            if ($originalStatus === ReservationStatus::Cancelled) {
                $statusField->addError(new FormError('A cancelled reservation cannot be reactivated.'));
                $entity->setStatus($originalStatus);

                return;
            }

            if ($originalStatus === ReservationStatus::Confirmed && $newStatus === ReservationStatus::Pending) {
                $statusField->addError(new FormError('A confirmed reservation cannot be moved back to Pending.'));
                $entity->setStatus($originalStatus);

                return;
            }

            // Confirming a pending reservation must verify venue capacity is still available.
            // Use DBAL directly so Doctrine's FlushMode::AUTO does not flush the in-memory
            // Pending -> Confirmed entity before validation finishes.
            if ($originalStatus === ReservationStatus::Pending && $newStatus === ReservationStatus::Confirmed) {
                foreach ($entity->getItems() as $item) {
                    $event = $item->getEvent();
                    $capacity = $event?->getVenue()?->getCapacity();
                    if ($event === null || $capacity === null) {
                        continue;
                    }

                    $sold = (int) $connection->fetchOne(
                        'SELECT COALESCE(SUM(i.quantity), 0)
                         FROM reservation_item i
                         INNER JOIN reservation r ON r.id = i.reservation_id
                         WHERE i.event_id = :eventId AND r.status = :status AND r.id <> :reservationId',
                        [
                            'eventId' => $event->getId(),
                            'status' => ReservationStatus::Confirmed->value,
                            'reservationId' => $entity->getId(),
                        ],
                    );

                    if ($sold + $item->getQuantity() > $capacity) {
                        $statusField->addError(new FormError(sprintf(
                            'Not enough seats left for "%s" (%d remaining).',
                            $event->getTitle(),
                            max(0, $capacity - $sold),
                        )));
                        $entity->setStatus($originalStatus);

                        return;
                    }
                }
            }
        });

        return $builder;
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if ($entityInstance instanceof Reservation) {
            $originalData = $entityManager->getUnitOfWork()->getOriginalEntityData($entityInstance);
            $originalStatus = $originalData['status'] ?? null;
            $newStatus = $entityInstance->getStatus();

            if ($originalStatus === ReservationStatus::Cancelled && $newStatus !== ReservationStatus::Cancelled) {
                $entityInstance->setStatus(ReservationStatus::Cancelled);

                throw new \LogicException('A cancelled reservation cannot be reactivated.');
            }

            if ($originalStatus === ReservationStatus::Confirmed && $newStatus === ReservationStatus::Pending) {
                $entityInstance->setStatus(ReservationStatus::Confirmed);

                throw new \LogicException('A confirmed reservation cannot be moved back to Pending.');
            }

            if ($originalStatus === ReservationStatus::Confirmed && $newStatus === ReservationStatus::Cancelled) {
                // Route Confirmed -> Cancelled through the domain method.
                $entityInstance->setStatus(ReservationStatus::Confirmed);
                $entityInstance->cancel();
            }
        }

        parent::updateEntity($entityManager, $entityInstance);
    }

    #[AdminRoute(path: '/{entityId}/cancel', name: 'cancel', options: ['methods' => ['POST']])]
    public function cancelReservation(
        AdminContext $context,
        Request $request,
        EntityManagerInterface $entityManager,
        AdminUrlGeneratorInterface $adminUrlGenerator,
    ): Response {
        $reservation = $context->getEntity()->getInstance();
        if (!$reservation instanceof Reservation) {
            throw $this->createNotFoundException('Reservation not found.');
        }

        if (!$this->isCsrfTokenValid('admin_cancel_reservation_'.$reservation->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($reservation->getStatus() !== ReservationStatus::Confirmed) {
            $this->addFlash('warning', 'Only confirmed reservations can be cancelled.');
        } else {
            // Admin cancellation works even after the event has started (e.g. refunds/corrections).
            $reservation->cancel();
            $entityManager->flush();
            $this->addFlash('success', sprintf('Reservation %s has been cancelled. Its tickets have been released.', $reservation->getReference()));
        }

        return $this->redirect(
            $adminUrlGenerator
                ->setController(self::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($reservation->getId())
                ->generateUrl()
        );
    }
}