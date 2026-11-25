<?php

namespace App\Controller\Admin;

use App\Entity\Event;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class EventCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return Event::class;
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();
        yield TextField::new('title');
        yield TextField::new('slug');
        yield TextareaField::new('description')->hideOnIndex();
        yield IntegerField::new('price', 'Price (millimes)');
        yield TextField::new('posterFilename', 'Poster filename')->hideOnIndex();
        yield DateTimeField::new('startAt');
        yield DateTimeField::new('endAt');

        yield AssociationField::new('category')
            ->setFormTypeOption('choice_label', 'name')
            ->onlyOnForms();

        yield AssociationField::new('venue')
            ->setFormTypeOption('choice_label', 'name')
            ->onlyOnForms();
    }
}