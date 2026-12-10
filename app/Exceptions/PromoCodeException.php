<?php

namespace App\Exceptions;

use Exception;

/**
 * Raised when a promo code cannot be applied. The message is safe to show to the user.
 */
class PromoCodeException extends Exception
{
}
