<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Contact page message, emailed to the shop. "Reply" in the mail app answers the customer. */
class ContactReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public ContactMessage $contact)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->contact;

        return (new MailMessage)
            ->subject("Contact form: {$c->name}")
            ->replyTo($c->email, $c->name)
            ->greeting('New message from the Contact page')
            ->line("**From:** {$c->name} ({$c->email})" . ($c->phone ? " · {$c->phone}" : ''))
            ->line($c->message)
            ->line('Reply to this email to answer ' . $c->name . '.')
            ->salutation(config('app.name') . ' website');
    }
}
