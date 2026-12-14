<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * No broadcast notifications go to users, so there is no private channel. Without this, Filament's
     * notifications component subscribes to App.Models.User.{id} and asks /broadcasting/auth, which
     * only exists for shop PCs (under /api).
     */
    public function receivesBroadcastNotificationsOn(): ?string
    {
        return null;
    }

    /**
     * Landing page after login: the route named by the first role's type, else home.
     */
    public function homeUrl(): string
    {
        $route = explode('|', $this->roles->first()?->type ?? '')[0];

        return Route::has($route) ? route($route) : route('home');
    }
}
