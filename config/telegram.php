<?php

/*
|--------------------------------------------------------------------------
| Telegram bot: order updates for customers, alerts for staff
|--------------------------------------------------------------------------
| Make a bot with @BotFather (/newbot) and put its token and username in .env.
| The token is a secret: .env only, never in git.
|
| How the shop hears "Start" in the bot:
| - Without TELEGRAM_WEBHOOK_SECRET (computer, or any server): the shop asks Telegram
|   for new messages (scheduler every minute, and right away while a customer connects).
| - With it (public HTTPS server): Telegram calls the shop. Run `php artisan telegram:webhook` once.
*/

return [
    'bot_token'      => env('TELEGRAM_BOT_TOKEN'),
    'bot_username'   => ltrim((string) env('TELEGRAM_BOT_USERNAME', ''), '@'),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    'timeout'        => (int) env('TELEGRAM_TIMEOUT', 10),
];
