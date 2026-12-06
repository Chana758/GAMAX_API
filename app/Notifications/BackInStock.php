<?php

namespace App\Notifications;

use App\Models\ProductVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// "It's back in stock" (email to the address given on the product page)
class BackInStock extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public ProductVariant $variant)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $product = $this->variant->product;
        $name = trim($product->name.($this->variant->title && $this->variant->title !== $product->name ? ' · '.$this->variant->title : ''));
        $url = rtrim((string) config('app.frontend_url'), '/').'/product/'.$product->slug;

        return (new MailMessage)
            ->subject("Back in stock: {$name}")
            ->greeting('Good news!')
            ->line("{$name} is back in stock at ".config('app.name').'.')
            ->line('Stock is limited, so order soon if you still want it.')
            ->action('See the product', $url)
            ->line('You get this email once, because you asked us to tell you.');
    }
}
