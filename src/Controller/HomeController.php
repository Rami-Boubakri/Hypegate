<?php

namespace App\Controller;

use App\Dto\EventSearch;
use App\Repository\CategoryRepository;
use App\Repository\EventRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(EventRepository $eventRepository, CategoryRepository $categoryRepository): Response
    {
        // Same query as the catalogue (published, not ended, soonest first),
        // with an empty search, so the home page never shows drafts.
        $upcoming = iterator_to_array($eventRepository->findPublishedBySearch(new EventSearch(), 1, 6));

        return $this->render('home/index.html.twig', [
            'upcoming' => $upcoming,
            'categories' => $categoryRepository->findBy([], ['name' => 'ASC']),
        ]);
    }
}