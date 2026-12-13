<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class LoginController extends Controller
{
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function googleRedirect()
    {
        $google = Socialite::driver('google');

        if ($domain = $this->googleDomain()) {
            // "hd" only pre-filters Google's account picker; googleCallback() is the real check.
            $google->with(['hd' => $domain]);
        }

        return $google->redirect();
    }

    public function googleCallback(Request $request)
    {
        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            Log::warning('Google login failed', ['error' => $e->getMessage()]);

            return $this->failSocialLogin('Google login was cancelled or expired. Please try again.');
        }

        $email = Str::lower((string) $google->getEmail());

        if (! ($google->user['email_verified'] ?? false)) {
            return $this->failSocialLogin('Please sign in with a verified Google account.');
        }

        $domain = $this->googleDomain();

        if ($domain && (($google->user['hd'] ?? null) !== $domain || ! Str::endsWith($email, '@'.$domain))) {
            return $this->failSocialLogin('Please sign in with your @'.$domain.' account.');
        }

        return $this->loginExistingUser($request, $email, 'No account found for '.$email.'.');
    }

    /** The Google Workspace domain sign-in is limited to, or null for any domain. */
    private function googleDomain(): ?string
    {
        return Str::lower(trim((string) config('services.google.domain'))) ?: null;
    }

    // Only existing accounts may sign in; admins create users, social logins never do.
    private function loginExistingUser(Request $request, ?string $email, string $notFound)
    {
        $user = $email
            ? User::whereRaw('lower(email) = ?', [Str::lower($email)])->first()
            : null;

        if (! $user) {
            return $this->failSocialLogin($notFound);
        }

        Auth::login($user);

        $request->session()->regenerate();

        return redirect()->intended($user->homeUrl());
    }

    private function failSocialLogin(string $message)
    {
        Notification::make()->danger()->title($message)->send();

        return redirect()->route('login');
    }
}
