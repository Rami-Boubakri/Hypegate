<?php

namespace App\Controller\Admin;

use App\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class UserCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Customer')
            ->setEntityLabelInPlural('Customers')
            ->setSearchFields(['firstName', 'lastName', 'email', 'phone'])
            ->overrideTemplate('crud/detail', 'admin/customer/detail.html.twig')
            ->setDefaultSort(['createdAt' => 'DESC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $viewReservations = Action::new('viewReservations', 'View reservations', 'fa fa-receipt')
            ->linkToUrl(fn (User $user): string => $this->generateUrl('admin_reservation_index', [
                'filters' => [
                    'user' => [
                        'comparison' => '=',
                        'value' => $user->getId(),
                    ],
                ],
            ]));

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $viewReservations)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id');
        yield TextField::new('firstName', 'First name');
        yield TextField::new('lastName', 'Last name');
        yield EmailField::new('email');
        yield BooleanField::new('enabled', 'Account enabled')->renderAsSwitch(false);
        yield TextField::new('phone');
        yield BooleanField::new('isVerified', 'Email verified')->renderAsSwitch(false);
        yield DateTimeField::new('createdAt', 'Created at');
    }
}