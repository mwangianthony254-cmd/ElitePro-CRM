<?php

namespace App\Notifications;

use App\Models\ClientUpdate;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email a client contact receives about their project. */
class ProjectProgress extends Notification
{
    public function __construct(public ClientUpdate $update, public ?User $manager) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("Update on {$this->update->project->name}")
            ->greeting("Hello {$this->update->contact->name},");
        foreach (preg_split('/\R+/', trim($this->update->message)) as $line) {
            $mail->line($line);
        }
        if ($this->manager) {
            $mail->replyTo($this->manager->email, $this->manager->name)
                ->line("Questions, or no longer want these updates? Reply to this email to reach {$this->manager->name}.");
        }

        return $mail->salutation('Salons Assured Kenya');
    }
}