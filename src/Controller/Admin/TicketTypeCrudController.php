<?php

namespace App\Controller\Admin;

use App\Entity\TicketType;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

class TicketTypeCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return TicketType::class;
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();
        yield TextField::new('name');
        yield IntegerField::new('quantity');
        yield IntegerField::new('sold')->hideOnForm();
        // The price is stored in millimes (int), like Event::$price.
        // divisor 1000 shows 25000 as "25.000" in the form and saves "25.000"
        // back as 25000; input "integer" makes the form return an int.
        yield MoneyField::new('price', 'Price')
            ->setCurrency('TND')
            ->setNumDecimals(3)
            ->setFormTypeOptions([
                'divisor' => 1000,
                'input' => 'integer',
            ])
            ->setHelp('In TND, for example 25.000 (use 0 for a free ticket).');
        yield AssociationField::new('event')
            ->setFormTypeOption('choice_label', 'title')
            ->onlyOnForms();
    }

    public function createNewFormBuilder(
        EntityDto $entityDto,
        KeyValueStore $formOptions,
        AdminContext $context,
    ): FormBuilderInterface {
        $builder = parent::createNewFormBuilder($entityDto, $formOptions, $context);
        $this->addCapacityCheck($builder);

        return $builder;
    }

    public function createEditFormBuilder(
        EntityDto $entityDto,
        KeyValueStore $formOptions,
        AdminContext $context,
    ): FormBuilderInterface {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $this->addCapacityCheck($builder);

        return $builder;
    }

    private function addCapacityCheck(FormBuilderInterface $builder): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $formEvent): void {
            $form = $formEvent->getForm();
            $ticketType = $form->getData();
            $quantityField = $form->get('quantity');

            if (!$ticketType instanceof TicketType || !$quantityField->isSynchronized()) {
                return;
            }

            $event = $ticketType->getEvent();
            $capacity = $event?->getVenue()?->getCapacity();
            $quantity = $quantityField->getData();

            if ($event === null || $capacity === null || !is_int($quantity) || $quantity <= 0) {
                return;
            }

            $totalQuantity = $quantity;

            foreach ($event->getTicketTypes() as $existingTicketType) {
                if ($existingTicketType !== $ticketType) {
                    $totalQuantity += $existingTicketType->getQuantity() ?? 0;
                }
            }

            if ($totalQuantity > $capacity) {
                $quantityField->addError(
                    new FormError('The total ticket quantity cannot exceed the venue capacity.'),
                );
            }
        });
    }
}