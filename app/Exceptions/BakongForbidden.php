<?php

namespace App\Exceptions;

/**
 * Bakong answered HTTP 403. Either this server's IP is not Cambodian, or the token
 * may not use that endpoint: some tokens may ask about one QR (check_transaction_by_md5)
 * but not several at once (check_transaction_by_md5_list).
 */
class BakongForbidden extends BakongException
{
}
