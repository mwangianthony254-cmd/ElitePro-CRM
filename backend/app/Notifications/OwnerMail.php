<?php

namespace App\Notifications;

use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Gives an owner their private link, or tells them that a decision is waiting. */
class OwnerMail extends Notification
{
    public function __construct(public ProjectLink $link, public ?ProjectDecision $decision = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $project = $this->link->project->name;
        $d = $this->decision;
        $mail = (new MailMessage)->subject($d ? "Your decision is needed: {$d->title}" : "Follow your project: $project")->greeting("Hello {$this->link->contact->name},");
        $d ? $mail->line("We need your decision on \"{$d->title}\" for \"$project\"".($d->answer_by ? ' by '.$d->answer_by->format('j F Y') : '').'.')
            : $mail->line("You can follow \"$project\" on your own page: each stage, who is responsible, what is delayed, the budget, and the decisions we need from you.");

        return $mail->action($d ? 'Read and answer' : 'Open your project page', $this->link->url())
            ->line('This link is private to you. Please do not forward it.')->salutation('Salons Assured Kenya');
    }
}
