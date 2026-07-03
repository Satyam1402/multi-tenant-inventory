<?php

namespace App\Exceptions;

use Exception;

/**
 * Thrown when a requested quantity would drop a product's stock below zero.
 */
class InsufficientStockException extends Exception {}
