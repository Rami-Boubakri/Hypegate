<?php

namespace App\Exception;

/**
 * Thrown when a cart cannot be turned into a reservation (sold out, event no
 * longer available, empty cart). The message is safe to show to the user.
 */
class CheckoutException extends \RuntimeException
{
}