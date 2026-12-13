<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\PosterController;
use App\Livewire\Shop\OrderPage;
use App\Livewire\Shop\ShopPage;
use Illuminate\Support\Facades\Route;

Route::redirect('/', 'home');

Route::middleware('auth')->get('home', function () {
    return redirect()->route(auth()->user()->can('admin:shops:view') ? 'admin.shops' : 'admin.users');
})->name('home');

Route::post('logout', [LoginController::class, 'logout'])->name('logout');

// Public customer pages: the shop link / QR code, and order tracking.
Route::get('s/{machine}', ShopPage::class)->name('shop');
Route::get('s/{machine}/poster', PosterController::class)->name('shop.poster');
Route::get('o/{order}', OrderPage::class)->name('order');
