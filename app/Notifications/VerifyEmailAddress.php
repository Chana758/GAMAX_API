<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

// "Confirm your email". The link is built in AppServiceProvider (VerifyEmail::createUrlUsing).
class VerifyEmailAddress extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirm your email for '.config('app.name'))
            ->greeting('Welcome to '.config('app.name').'!')
            ->line('Please confirm that this is your email address, so we can send you your order updates.')
            ->action('Confirm my email', $url)
            ->line('The link works for 24 hours. If you did not create an account, you can ignore this email.');
    }
}
