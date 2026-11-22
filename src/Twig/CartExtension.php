<?php

namespace App\Twig;

use App\Service\CartService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class CartExtension extends AbstractExtension
{
    public function __construct(private readonly CartService $cart)
    {
    }

    public function getFunctions(): array
    {
        return [
            // {{ cart_count() }}: number of tickets in the current user's cart.
            new TwigFunction('cart_count', $this->cart->count(...)),
        ];
    }
}