<?php

namespace App\Exceptions;

use Exception;

/**
 * Thrown when a request reuses an Idempotency-Key that another request for
 * the same user/tenant is concurrently still processing (no completed order
 * to return yet, so the client should retry rather than get a duplicate).
 */
class IdempotencyConflictException extends Exception {}
