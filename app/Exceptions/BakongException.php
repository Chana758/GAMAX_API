<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Bakong could not answer: no token, token expired or refused, IP not allowed
 * (the production API only accepts Cambodian IPs), too many requests, timeout...
 * The payment is NOT treated as unpaid: the next check simply tries again.
 */
class BakongException extends RuntimeException
{
}
