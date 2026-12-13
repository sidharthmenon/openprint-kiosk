<?php

namespace App\Livewire\Auth;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

class ForgotPage extends Component implements HasForms
{
    use InteractsWithForms;

    public ?array $data = [];

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('email')->email()->required(),
        ])
            ->statePath('data');
    }

    public function login()
    {

        $data = $this->form->getState();

        Password::sendResetLink(
            ['email' => $data['email']]
        );

        // Same answer for known and unknown emails, so the form can't be used to find accounts.
        Notification::make()->success()->title('If this email has an account, a reset link was sent.')->send();

    }

    #[Layout('components.layouts.blank')]
    public function render()
    {
        return view('livewire.auth.forgot');
    }
}
