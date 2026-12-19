<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail every new passkey sets off — the account holder's one chance to notice a passkey
 * they did not add.
 *
 * WHY A MAIL AT ALL: a passkey is a way in that outlives the password. Changing the password
 * ends the other sessions and rotates remember-me (UpdateUserPassword), but it leaves every
 * passkey in place — they are a separate way in, and a reader changing a password for any other
 * reason must not lose them. So somebody who once knew the password could plant a passkey and
 * keep it through the change that was meant to lock them out, and a passkey sign-in asks for no
 * two-factor code either. The defence is that nobody can add one silently: the mail names it,
 * says what to do if it was not the reader, and links to the list it can be removed from.
 *
 * Takes the passkey's NAME rather than the model: the mail says what the row is called on the
 * dashboard, and needs nothing else of it.
 */
class PasskeyAddedNotification extends Notification
{
    /** The name the new passkey carries on the dashboard. */
    public function __construct(public readonly string $passkeyName) {}

    /**
     * Determine the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Build the mail: what was added, that nothing is needed if it was the reader, and what to do
     * if it was not.
     */
    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('mail.passkey_added.subject'))
            ->greeting(__('mail.greeting'))
            ->line(__('mail.passkey_added.line_1', ['name' => $this->passkeyName]))
            ->line(__('mail.passkey_added.line_2'))
            ->line(__('mail.passkey_added.line_3'))
            ->action(__('mail.passkey_added.action'), route('dashboard').'#passkeysSection')
            ->salutation(__('mail.salutation'));
    }
}
