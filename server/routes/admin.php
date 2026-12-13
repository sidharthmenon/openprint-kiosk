<?php

use App\Livewire\Admin\Order\OrderPage;
use App\Livewire\Admin\Role\RolePage;
use App\Livewire\Admin\Shop\ShopPage;
use App\Livewire\Admin\User\UserPage;
use Illuminate\Support\Facades\Route;

Route::get('/users', UserPage::class)->middleware('can:admin:users:view')->name('users');
Route::get('/roles', RolePage::class)->middleware('can:admin:roles:view')->name('roles');
Route::get('/shops', ShopPage::class)->middleware('can:admin:shops:view')->name('shops');
Route::get('/orders', OrderPage::class)->middleware('can:admin:orders:view')->name('orders');
