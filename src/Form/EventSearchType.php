<?php

namespace App\Form;

use App\Dto\EventSearch;
use App\Repository\CategoryRepository;
use App\Repository\VenueRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class EventSearchType extends AbstractType
{
    public function __construct(
        private CategoryRepository $categoryRepository,
        private VenueRepository $venueRepository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('q', SearchType::class, [
                'label' => 'Search',
                'required' => false,
                'empty_data' => '',
                'attr' => [
                    'maxlength' => 100,
                    'placeholder' => 'Title or description',
                ],
            ])
            ->add('category', ChoiceType::class, [
                'label' => 'Category',
                'required' => false,
                'placeholder' => 'All categories',
                'choices' => $this->categoryChoices(),
            ])
            ->add('city', ChoiceType::class, [
                'label' => 'City',
                'required' => false,
                'placeholder' => 'All cities',
                'choices' => $this->cityChoices(),
            ])
            ->add('from', DateType::class, [
                'label' => 'From',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'invalid_message' => 'Please enter a valid date.',
            ])
            ->add('to', DateType::class, [
                'label' => 'To',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'invalid_message' => 'Please enter a valid date.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventSearch::class,
            'method' => 'GET',
            'csrf_protection' => false,
            'allow_extra_fields' => true,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }

    /**
     * @return array<string, string>
     */
    private function categoryChoices(): array
    {
        $choices = [];
        foreach ($this->categoryRepository->findBy([], ['name' => 'ASC']) as $category) {
            if ($category->getName() && $category->getSlug()) {
                $choices[$category->getName()] = $category->getSlug();
            }
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function cityChoices(): array
    {
        $cities = $this->venueRepository->createQueryBuilder('v')
            ->select('DISTINCT v.city')
            ->orderBy('v.city', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        $choices = [];
        foreach ($cities as $city) {
            if (\is_string($city) && $city !== '') {
                $choices[$city] = $city;
            }
        }

        return $choices;
    }
}