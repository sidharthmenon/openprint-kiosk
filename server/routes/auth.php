<?php

use App\Http\Controllers\Auth\LoginController;
use App\Livewire\Auth\ForgotPage;
use App\Livewire\Auth\LoginPage;
use App\Livewire\Auth\ResetPage;
use Illuminate\Support\Facades\Route;

Route::get('login', LoginPage::class)->name('login');
Route::get('password/forgot', ForgotPage::class)->name('password.forgot');
Route::get('password/reset', ResetPage::class)->name('password.reset');

Route::get('login/google', [LoginController::class, 'googleRedirect'])->name('login.google');
Route::get('oauth/google/callback', [LoginController::class, 'googleCallback'])->name('login.google.callback');
