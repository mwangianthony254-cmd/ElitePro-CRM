<?php

namespace App\Notifications;

use App\Models\MarketingLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Gives a client their private marketing page. */
class MarketingMail extends Notification
{
    public function __construct(public MarketingLink $link, public int $waiting) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = $this->waiting;

        return (new MailMessage)->subject($n ? "Content waiting for your approval: {$this->link->account->name}" : "Your marketing page: {$this->link->account->name}")
            ->greeting("Hello {$this->link->contact->name},")
            ->line($n ? ($n === 1 ? 'One piece of content is' : "$n pieces of content are").' waiting for your answer. Nothing is published until you approve it.' : 'On your own page you can follow what is planned, what was published and the results.')
            ->action('Open your marketing page', $this->link->url())
            ->line('This link is private to you. Please do not forward it.')->salutation('Salons Assured Kenya');
    }
}
