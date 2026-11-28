<?php

namespace App\Console\Commands;

use App\Services\StockAlertService;
use Illuminate\Console\Command;

// Safety net: back-in-stock emails also go out when staff edit a product or an order is cancelled.
class SendStockAlerts extends Command
{
    protected $signature = 'stock-alerts:send';

    protected $description = 'Email customers who asked to be told when a sold-out product is back';

    public function handle(StockAlertService $alerts): int
    {
        $this->info('Sent '.$alerts->sendAvailable().' back-in-stock email(s).');

        return self::SUCCESS;
    }
}
