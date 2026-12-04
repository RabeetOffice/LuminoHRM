<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A password an Admin or HR generated, with the sign-in address. Never queued (GenerateUserPassword sends it with
 * notifyNow): a queued notification would keep the password in the jobs table.
 */
class GeneratedPasswordNotification extends Notification
{
    public function __construct(#[\SensitiveParameter] private readonly string $password, private readonly bool $mustChange) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = (string) settings('company.name');
        $name = $notifiable instanceof User ? $notifiable->name : '';
        $email = $notifiable instanceof User ? $notifiable->email : '';

        $message = (new MailMessage)
            ->subject('Your Lumino HRM password')
            ->greeting('Hello '.$name.',')
            ->line("A password has been set for your {$company} account.")
            ->line('Email: '.$email)
            ->line('Password: '.$this->password)
            ->action('Sign in', url(route('login', [], false)));

        return $this->mustChange
            ? $message->line('You will be asked to choose your own password when you sign in.')
            : $message->line('You can change it at any time in Settings > Password.');
    }
}
