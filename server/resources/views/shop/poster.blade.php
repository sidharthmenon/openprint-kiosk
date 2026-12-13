<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $machine->business_name }} · Print from your phone</title>
    <style>
        @page { size: A4; margin: 20mm; }
        body { font-family: system-ui, sans-serif; text-align: center; color: #111; }
        h1 { font-size: 40px; margin: 0 0 8px; }
        p { font-size: 20px; margin: 4px 0; }
        img { width: 110mm; height: 110mm; margin: 24px auto; display: block; }
        .url { font-family: monospace; font-size: 16px; word-break: break-all; }
        @media print { button { display: none; } }
    </style>
</head>
<body>
    <h1>{{ $machine->business_name }}</h1>
    <p>Scan to print from your phone</p>
    <img src="{{ $qr }}" alt="QR code for {{ $url }}">
    <p>1. Scan · 2. Upload your files · 3. Collect your prints</p>
    <p class="url">{{ $url }}</p>
    <button onclick="window.print()">Print poster</button>
</body>
</html>
