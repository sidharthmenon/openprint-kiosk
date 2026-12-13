<?php

namespace App\Livewire\Auth;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

class LoginPage extends Component implements HasForms
{
    use InteractsWithForms;

    public ?array $data = [];

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('email')->email()->required(),
            TextInput::make('password')
                ->hint(str('[Forgot your password?](/password/forgot)')->inlineMarkdown()->toHtmlString())
                ->password()->required()->revealable(),
        ])
            ->statePath('data');
    }

    public function login()
    {

        $data = $this->form->getState();

        $key = 'login:'.Str::lower($data['email']).'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            Notification::make()->danger()->title("Too many attempts. Try again in {$seconds} seconds.")->send();

            return;
        }

        if (Auth::attempt($data, true)) {

            RateLimiter::clear($key);

            session()->regenerate();

            return redirect()->intended(Auth::user()->homeUrl());
        }

        RateLimiter::hit($key);

        Notification::make()->danger()->title('Invalid Credentials')->send();

    }

    #[Layout('components.layouts.blank')]
    public function render()
    {
        return view('livewire.auth.login');
    }
}
