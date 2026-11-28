<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramLinks;
use Illuminate\Console\Command;

/** php artisan telegram:poll — read the bot's new messages (scheduled every minute without a webhook). */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll';

    protected $description = 'Fetch new messages sent to the Telegram bot (customers pressing Start)';

    public function handle(TelegramLinks $links): int
    {
        $this->info('Handled ' . $links->poll() . ' message(s).');

        return self::SUCCESS;
    }
}
