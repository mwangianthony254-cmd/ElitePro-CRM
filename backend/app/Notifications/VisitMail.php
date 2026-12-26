<?php

namespace App\Notifications;

use App\Models\Visit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email a client contact or a consultant receives about one visit. */
class VisitMail extends Notification
{
    public function __construct(public string $kind, public Visit $visit, public string $name, public string $url, public bool $toClient) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $v = $this->visit;
        $when = $v->starts_at->format('l j F, g:i A');
        [$subject, $first] = match ($this->kind) {
            'changed' => ["Changed: {$v->title}, $when", "The plan for \"{$v->title}\" has changed. It is now on $when."],
            'cancelled' => ["Cancelled: {$v->title}, $when", "\"{$v->title}\" on $when has been cancelled."],
            'approve' => ["Please approve: {$v->title}", "\"{$v->title}\" on {$v->starts_at->format('l j F')} is finished and we have checked the report."],
            default => ["{$v->title}, $when", $this->toClient ? "\"{$v->title}\" is scheduled for $when." : "You are assigned to \"{$v->title}\" at {$v->client->name} on $when."],
        };
        $mail = (new MailMessage)->subject($subject)->greeting("Hello {$this->name},")->line($first);
        if ($this->kind === 'cancelled') {
            return $mail->salutation('Salons Assured Kenya');
        }
        if ($this->kind === 'approve') {
            return $mail->line('Please read what was done, then approve it or tell us what is missing.')->action('Review the work', $this->url)
                ->line('This link is private to you.')->salutation('Salons Assured Kenya');
        }
        if ($this->toClient) {
            $mail->line("Your consultant is {$v->consultant->name}.");
        }
        if ($v->details) {
            $mail->line('What it covers: '.$v->details);
        }

        return ($this->toClient ? $mail->action('Confirm or change', $this->url)->line('This link is private to you. You can also ask for another time, decline or raise a concern there.')
            : $mail->action('Open the visit', $this->url))->salutation('Salons Assured Kenya');
    }
}
