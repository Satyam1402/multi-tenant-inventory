<?php

namespace App\Exceptions;

use Exception;

/**
 * Thrown when an order status transition is not allowed (e.g. confirming a
 * non-pending order, or cancelling an already-cancelled order).
 */
class InvalidOrderStatusException extends Exception {}
