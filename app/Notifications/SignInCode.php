<?php

namespace App\Notifications;

use App\Models\OTP;
use App\Services\Sms\SmsText;
use App\Support\SmsTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The 6-digit code for signing in without a password, by SMS or email (whichever route it is sent
 * to). CodeLoginController sends it with notifyNow(): the customer is waiting on the page, so it
 * does not wait for the queue worker.
 */
class SignInCode extends Notification implements ShouldQueue
{
    use Queueable;

    /** The code itself: only its hash is stored (OTP), so it travels with the notification. */
    public string $code;

    public function __construct(public OTP $otp, ?string $code = null)
    {
        $this->code = (string) ($code ?? $otp->plainCode);
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : ['mail'];
    }

    public function toSms(object $notifiable): SmsText
    {
        return SmsTypes::render('login_code', ['code' => $this->code]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your iruali sign-in code'))
            ->greeting(__('Your sign-in code'))
            ->line(\App\Support\EmailParts::code((string) $this->code, __('Your code')))
            ->line(__('It expires in 10 minutes and works once. Never share it with anyone: iruali will never ask you for it.'))
            ->line(__('If you did not try to sign in, you can ignore this email; your account is safe.'));
        // In the inbox: the code and its warning, not the first line; no help strip under a code
        $mail->viewData = ['preheader' => __('Your sign-in code is :code. It expires in 10 minutes. Never share it.', ['code' => $this->code]), 'hideHelp' => true];

        return $mail;
    }
}
