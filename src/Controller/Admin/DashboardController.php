<?php

namespace App\Controller\Admin;

use App\Repository\ReservationRepository;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly ReservationRepository $reservationRepository,
    ) {
    }

    public function index(): Response
    {
        return $this->render('admin/dashboard.html.twig', [
            'dailyRevenue' => $this->reservationRepository->findDailyConfirmedRevenue(),
            'eventSales' => $this->reservationRepository->findConfirmedTicketSalesByEvent(),
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Events Platform');
    }

    public function configureAssets(): Assets
    {
        // Loaded on every EasyAdmin page. The layout override passes the
        // project CSP nonce into importmap() so the inline importmap is allowed.
        return Assets::new()
            ->addAssetMapperEntry('admin')
            // A plain stylesheet link: importing CSS from admin.js would need a
            // data: URL module, which the CSP (script-src 'self' + nonce) blocks.
            ->addCssFile('styles/confirm.css');
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Dashboard', 'fa fa-home');
        yield MenuItem::linkTo(CategoryCrudController::class, 'Categories', 'fa fa-tags');
        yield MenuItem::linkTo(VenueCrudController::class, 'Venues', 'fa fa-map-marker-alt');
        yield MenuItem::linkTo(EventCrudController::class, 'Events', 'fa fa-calendar');
        yield MenuItem::linkTo(TicketTypeCrudController::class, 'Ticket Types', 'fa fa-ticket');
        yield MenuItem::linkTo(ReservationCrudController::class, 'Reservations', 'fa fa-receipt');
        yield MenuItem::linkTo(UserCrudController::class, 'Customers', 'fa fa-users');
    }
}