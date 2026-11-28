<?php

namespace App\Exceptions;

use RuntimeException;

/** Telegram refused or did not answer. $blocked: the person blocked the bot or deleted the chat. */
class TelegramException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $blocked = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
