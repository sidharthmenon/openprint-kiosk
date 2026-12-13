<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Machine;
use chillerlan\QRCode\QRCode;
use Illuminate\Contracts\View\View;

/** Printable A4 poster with the shop's ordering link as a QR code. */
class PosterController extends Controller
{
    public function __invoke(Machine $machine): View
    {
        $url = route('shop', $machine);

        return view('shop.poster', ['machine' => $machine, 'url' => $url, 'qr' => (new QRCode)->render($url)]);
    }
}
