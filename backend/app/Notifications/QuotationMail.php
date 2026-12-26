<?php

namespace App\Notifications;

use App\Models\Quotation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email that gives a client the private link to their quotation. */
class QuotationMail extends Notification
{
    public function __construct(public Quotation $quotation) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $q = $this->quotation;

        return (new MailMessage)->subject("Quotation {$q->code}: {$q->title}")->greeting('Hello '.($q->recipient()['name'] ?? $q->business()).',')
            ->line("Here is our quotation for \"{$q->title}\". You can read it, download it, accept it or ask for changes.")
            ->line("It is valid until {$q->valid_until->format('j F Y')}.")
            ->action('Read the quotation', $q->url())
            ->line('This link is private to you.')->salutation('Salons Assured Kenya');
    }
}
