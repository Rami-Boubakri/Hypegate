<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class AppExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('price', $this->formatPrice(...)),
        ];
    }

    /**
     * Format a price stored in millimes as a TND label.
     * 0 millimes is shown as "Free". 25000 millimes becomes "25.000 TND".
     */
    public function formatPrice(int $price): string
    {
        if ($price === 0) {
            return 'Free';
        }

        return number_format($price / 1000, 3, '.', ' ').' TND';
    }
}