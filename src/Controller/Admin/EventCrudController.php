<?php

namespace App\Controller\Admin;

use App\Entity\Event;
use App\Entity\ReservationItem;
use App\Enum\EventStatus;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ImageField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\Regex;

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

        yield ChoiceField::new('status', 'Status')->setChoices([
            'Draft' => EventStatus::Draft,
            'Published' => EventStatus::Published,
            'Cancelled' => EventStatus::Cancelled,
        ]);

        yield TextField::new('slug')->setFormTypeOption('constraints', [
            new Regex(
                pattern: '/\A[a-z0-9-]+\z/',
                message: 'Use only lowercase letters, numbers, and hyphens in the slug.',
            ),
        ]);

        yield TextareaField::new('description')->hideOnIndex();
        yield IntegerField::new('price', 'Price (millimes)');

        yield ImageField::new('posterFilename', 'Poster')
            ->setBasePath('/uploads/posters')
            ->setUploadDir('public/uploads/posters')
            ->setRequired(false)
            ->setFileConstraints(new Image(
                maxSize: '5M',
                mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
            ))
            ->setUploadedFileNamePattern(static function (UploadedFile $file): string {
                $extension = match ($file->getMimeType()) {
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    default => 'bin',
                };

                return bin2hex(random_bytes(16)) . '.' . $extension;
            })
            ->hideOnIndex();

        yield DateTimeField::new('startAt');
        yield DateTimeField::new('endAt');

        yield AssociationField::new('category')
            ->setFormTypeOption('choice_label', 'name')
            ->onlyOnForms();

        yield AssociationField::new('venue')
            ->setFormTypeOption('choice_label', 'name')
            ->onlyOnForms();
    }

    public function createNewFormBuilder(
        EntityDto $entityDto,
        KeyValueStore $formOptions,
        AdminContext $context,
    ): FormBuilderInterface {
        $builder = parent::createNewFormBuilder($entityDto, $formOptions, $context);

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $formEvent): void {
            $form = $formEvent->getForm();
            $event = $form->getData();
            $poster = $form->get('posterFilename');

            if ($event instanceof Event
                && !$event->getPosterFilename()
                && $poster->isValid()
            ) {
                $poster->addError(new FormError('Please upload a poster.'));
            }
        }, -1024);

        return $builder;
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::BATCH_DELETE);
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if ($entityInstance instanceof Event) {
            $hasTicketTypes = !$entityInstance->getTicketTypes()->isEmpty();
            $hasReservations = $entityManager->getRepository(ReservationItem::class)
                ->count(['event' => $entityInstance]) > 0;

            if ($hasTicketTypes || $hasReservations) {
                $this->addFlash(
                    'warning',
                    'This event has ticket types or reservations and cannot be deleted. Set its status to Cancelled instead.',
                );

                return;
            }
        }

        parent::deleteEntity($entityManager, $entityInstance);
    }
}