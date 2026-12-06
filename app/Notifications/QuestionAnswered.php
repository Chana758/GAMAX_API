<?php

namespace App\Notifications;

use App\Models\ProductQuestion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

// "We answered your question" (bell + email)
class QuestionAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public ProductQuestion $question)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    private function url(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/product/'.$this->question->product->slug.'#questions';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('We answered your question about '.$this->question->product->name)
            ->greeting('Hi '.Str::before((string) $notifiable->name, ' ').',')
            ->line('You asked: "'.Str::limit($this->question->question, 300).'"')
            ->line('Our answer: "'.Str::limit((string) $this->question->answer, 600).'"')
            ->action('See it on the product page', $this->url());
    }

    public function toArray(object $notifiable): array
    {
        return [
            'event'   => 'question_answered',
            'title'   => 'Your question was answered',
            'message' => Str::limit($this->question->product->name.': '.$this->question->answer, 140),
            'url'     => '/product/'.$this->question->product->slug.'#questions',
        ];
    }
}
