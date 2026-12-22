<?php

namespace App\Notifications;

use App\Models\GroupInvitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamInvitation extends Notification
{
    public function __construct(
        private readonly GroupInvitation $invitation,
        private readonly string $inviterEmail,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The inviter's email, not their name: names are free text and render as markdown.
        return (new MailMessage)
            ->subject('You have a TicketLens team invitation')
            ->line("{$this->inviterEmail} invited you to join their TicketLens team.")
            ->action('Review invitation', route('console.invitations.show', $this->invitation))
            ->line('This invitation expires in ' . GroupInvitation::VALID_DAYS . ' days.')
            ->line('Nothing changes on your account unless you accept.');
    }
}
