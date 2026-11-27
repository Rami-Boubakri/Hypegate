<?php

namespace App\Controller;

use App\Dto\EventSearch;
use App\Form\EventSearchType;
use App\Repository\EventRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EventController extends AbstractController
{
    private const int PER_PAGE = 9;

    #[Route('/events', name: 'app_event_index', methods: ['GET'])]
    public function index(Request $request, EventRepository $eventRepository): Response
    {
        $search = new EventSearch();
        $form = $this->createForm(EventSearchType::class, $search);
        $form->handleRequest($request);

        // Invalid dates, an overly long q, a forged choice or a bad price /
        // tickets value are ignored rather than blocking the catalogue.
        // The list still renders with the other filters.
        if ($form->isSubmitted() && !$form->isValid()) {
            if (!$form->get('q')->isValid()) {
                $search->setQ(null);
            }
            if (!$form->get('category')->isValid()) {
                $search->setCategory(null);
            }
            if (!$form->get('city')->isValid()) {
                $search->setCity(null);
            }
            if (!$form->get('from')->isValid()) {
                $search->setFrom(null);
            }
            if (!$form->get('to')->isValid()) {
                $search->setTo(null);
            }
            // "abc", a negative price or a huge number: drop that filter only.
            if (!$form->get('maxPrice')->isValid()) {
                $search->setMaxPrice(null);
            }
            if (!$form->get('minTickets')->isValid()) {
                $search->setMinTickets(null);
            }
        }

        $page = $this->resolvePage($request->query->get('page'));

        $paginator = $eventRepository->findPublishedBySearch($search, $page, self::PER_PAGE);
        $total = count($paginator);
        // Doctrine Paginator counts the full result set; materialise this page
        // so the template can detect an empty page (e.g. page=99).
        $events = iterator_to_array($paginator, false);
        $pageCount = $total > 0 ? (int) ceil($total / self::PER_PAGE) : 1;

        $response = $this->render('event/index.html.twig', [
            'searchForm' => $form,
            'events' => $events,
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
        ]);
        // Invalid GET filters (a bad date, etc.) must not turn the catalogue
        // into HTTP 422; we ignore the bad field and still show results.
        $response->setStatusCode(Response::HTTP_OK);

        return $response;
    }

    #[Route('/events/{slug}', name: 'app_event_show', methods: ['GET'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, EventRepository $eventRepository): Response
    {
        $event = $eventRepository->findPublishedBySlug($slug);
        if (!$event) {
            throw $this->createNotFoundException('Event not found.');
        }

        return $this->render('event/show.html.twig', [
            'event' => $event,
        ]);
    }

    /**
     * Missing, zero, negative, or non-numeric page values are treated as page 1.
     * A page number past the last page is allowed and yields an empty list.
     */
    private function resolvePage(mixed $page): int
    {
        if (\is_int($page) && $page >= 1) {
            return $page;
        }

        if (\is_string($page) && ctype_digit($page) && (int) $page >= 1) {
            return (int) $page;
        }

        return 1;
    }
}