<?php

namespace App\Services\Accounts;

use App\Models\User;
use App\Services\Payments\UnfulfilledPayments;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

/**
 * Sends the set-password link for JVZoo buyers. Token lifetime comes from
 * config('auth.passwords.users.expire') (long-lived, days).
 *
 * A mail failure never throws: it is logged and recorded through the
 * dead-letter path (provider 'system', kind 'set_password_mail') so the link
 * can be re-sent.
 */
class SetPasswordLink
{
    public function __construct(private UnfulfilledPayments $unfulfilled)
    {
    }

    public function send(User $user): bool
    {
        try {
            $token = Password::broker()->createToken($user);
            $url = config('jvzoo.set_password_url') . '?' . http_build_query([
                'token' => $token,
                'email' => $user->email,
            ]);

            Mail::raw(
                "Welcome! Set your password here: {$url}",
                function ($message) use ($user) {
                    $message->to($user->email)->subject('Set your password');
                }
            );

            return true;
        } catch (\Throwable $e) {
            Log::error('set-password mail failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            $this->unfulfilled->record('system', 'setpw:' . $user->id . ':' . now()->timestamp, 'set_password_mail', [
                'event_type' => 'set_password_mail',
                'reference' => (string) $user->id,
                'metadata' => ['user_id' => $user->id, 'email' => $user->email],
                'reason' => 'mail_failed',
            ]);

            return false;
        }
    }
}
