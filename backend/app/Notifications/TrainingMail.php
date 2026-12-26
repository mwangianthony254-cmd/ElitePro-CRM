<?php

namespace App\Notifications;

use App\Models\Enrolment;
use App\Models\TrainingLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Gives a learner or a business owner their private training page. */
class TrainingMail extends Notification
{
    public function __construct(public Enrolment|TrainingLink $link) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $owner = $this->link instanceof TrainingLink;
        $title = $this->link->training?->title ?? $this->link->course->title;
        $first = $this->link->training?->sessions->first();

        return (new MailMessage)->subject($owner ? "Your team's training: $title" : "Your training: $title")
            ->greeting('Hello '.($owner ? $this->link->contact->name : $this->link->name).',')
            ->line($owner ? "You can follow \"$title\" on your own page: attendance, progress and results. You can also tell us whether your team uses what they learned."
                : "You are on \"$title\"".($first ? ', starting '.$first->starts_at->format('l j F Y \a\t H:i') : '').'. Your page has the schedule, the learning material, and your exam and assignment if there are any.')
            ->action('Open your training page', $this->link->url())
            ->line('This link is private to you. Please do not forward it.')->salutation('Salons Assured Kenya');
    }
}
