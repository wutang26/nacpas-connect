<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 16px;
            background: #e9ecef;
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
        }

        .toolbar {
            max-width: 520px;
            margin: 0 auto 16px;
            display: flex;
            justify-content: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .toolbar button {
            border: 0;
            border-radius: 6px;
            padding: 11px 16px;
            background: #176b42;
            color: #fff;
            font-weight: 700;
            cursor: pointer;
        }

        .toolbar .secondary {
            background: #475569;
        }

        /* Existing 58mm / 80mm thermal layout */
        .paper {
            width: {{ $paperWidth }}mm;
            margin: 0 auto;
            background: #fff;
        }

        .voucher {
            width: 100%;
            min-height: 38mm;
            padding: 3mm 2mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            border-bottom: 1px dashed #555;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .brand {
            font-size: 15px;
            font-weight: 900;
            letter-spacing: 1.5px;
            color: #123d2b;
        }

        .site {
            margin-top: 2px;
            font-size: 9px;
        }

        .package {
            margin-top: 3px;
            font-size: 11px;
            font-weight: 700;
        }

        .price {
            margin-top: 2px;
            font-size: 11px;
            color: #176b42;
            font-weight: 700;
        }

        .code {
            margin-top: 5px;
            font-family: "Courier New", monospace;
            font-size: 13px;
            font-weight: 900;
            letter-spacing: 1px;
            overflow-wrap: anywhere;
        }

        .qr {
            width: 25mm;
            height: 25mm;
            margin-top: 4px;
            object-fit: contain;
        }

        .instructions {
            margin-top: 3px;
            font-size: 8px;
        }

        .expiry {
            margin-top: 2px;
            font-size: 8px;
        }

        /* NACPASI A4 layout: 3 columns x 4 rows */
        .a4-paper {
            width: 194mm;
            margin: 0 auto;
        }

        .a4-page {
            width: 194mm;
            height: 281mm;
            padding: 0;
            margin: 0 auto 16px;
            background: #fff;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            grid-template-rows: repeat(4, minmax(0, 1fr));
            gap: 3mm;
            page-break-after: always;
            break-after: page;
        }

        .a4-page:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .a4-voucher {
            min-width: 0;
            min-height: 0;
            overflow: hidden;
            position: relative;
            border: 1px solid #176b42;
            border-radius: 3mm;
            padding: 3mm 2mm 2mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            background: #fff;
            break-inside: avoid;
        }

        .a4-voucher::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3mm;
            background: #123d2b;
        }

        .a4-logo {
            width: auto;
            max-width: 34mm;
            height: 10mm;
            margin-top: 1mm;
            object-fit: contain;
        }

        .a4-brand {
            margin-top: 1mm;
            color: #123d2b;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1px;
        }

        .a4-site {
            margin-top: 1mm;
            color: #475569;
            font-size: 7px;
            line-height: 1.2;
            max-width: 100%;
            overflow-wrap: anywhere;
        }

        .a4-package {
            margin-top: 2mm;
            color: #123d2b;
            font-size: 9px;
            font-weight: 800;
            line-height: 1.2;
        }

        .a4-price {
            margin-top: 1mm;
            color: #e87524;
            font-size: 10px;
            font-weight: 900;
        }

        .a4-code-label {
            margin-top: 2mm;
            color: #64748b;
            font-size: 6px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .a4-code {
            margin-top: 1mm;
            color: #123d2b;
            font-family: "Courier New", monospace;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: .5px;
            overflow-wrap: anywhere;
        }

        .a4-qr {
            width: 22mm;
            height: 22mm;
            margin-top: 1.5mm;
            object-fit: contain;
        }

        .a4-instructions {
            margin-top: 1mm;
            color: #334155;
            font-size: 6px;
            line-height: 1.3;
        }

        .a4-expiry {
            margin-top: 1mm;
            color: #64748b;
            font-size: 6px;
        }

        .a4-footer {
            margin-top: auto;
            padding-top: 1mm;
            width: 100%;
            border-top: 1px solid #e2e8f0;
            color: #176b42;
            font-size: 6px;
            font-weight: 700;
        }

        @page {
            @if(($paperFormat ?? '58') === 'a4')
                size: A4 portrait;
                margin: 8mm;
            @else
                size: {{ $paperWidth }}mm auto;
                margin: 2mm;
            @endif
        }

        @media print {
            body {
                margin: 0;
                padding: 0;
                background: #fff;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .toolbar {
                display: none !important;
            }

            @if(($paperFormat ?? '58') === 'a4')
                .a4-paper {
                    width: 194mm;
                    margin: 0;
                }

                .a4-page {
                    margin: 0;
                    box-shadow: none;
                }
            @else
                .paper {
                    width: 100%;
                    margin: 0;
                }

                .voucher {
                    page-break-after: auto;
                }
            @endif
        }
    </style>
</head>
<body>
    @unless(request()->boolean('embedded'))
        <div class="toolbar">
            <button onclick="window.print()">Print / Save as PDF</button>
            <button class="secondary" onclick="window.close()">Close</button>
        </div>
    @endunless

    @if(($paperFormat ?? '58') === 'a4')
        <main class="a4-paper">
            @foreach(collect($vouchers)->chunk(12) as $page)
                <section class="a4-page">
                    @foreach($page as $voucher)
                        <article class="a4-voucher">
                            <img
                                class="a4-logo"
                                src="{{ asset('images/logo.png') }}"
                                alt="NACPASI"
                            >

                            <div class="a4-brand">NACPASI WIFI</div>
                            <div class="a4-site">{{ $siteName }}</div>

                            <div class="a4-package">
                                {{ $voucher['package_name'] ?? $packageName ?? 'WiFi Access' }}
                            </div>

                            <div class="a4-price">
                                {{ $voucher['currency'] }} {{ number_format((float) $voucher['price'], 2) }}
                            </div>

                            <div class="a4-code-label">Your WiFi voucher code</div>
                            <div class="a4-code">{{ $voucher['code'] }}</div>

                            <img
                                class="a4-qr"
                                src="{{ $voucher['qr'] }}"
                                alt="Voucher QR Code"
                            >

                            <div class="a4-instructions">
                                Scan QR to open the portal, then enter your voucher code
                            </div>

                            @if($voucher['expires_at'])
                                <div class="a4-expiry">
                                    Expires:
                                    {{ \Illuminate\Support\Carbon::parse($voucher['expires_at'])->format('d/m/Y H:i') }}
                                </div>
                            @endif

                            <div class="a4-footer">
                                CONNECT. MANAGE. GROW.
                            </div>
                        </article>
                    @endforeach
                </section>
            @endforeach
        </main>
    @else
        <main class="paper">
            @foreach ($vouchers as $voucher)
                <article class="voucher">
                    <div class="brand">NACPASI</div>
                    <div class="site">{{ $siteName }}</div>

                    <div class="package">
                        {{ $voucher['package_name'] ?? $packageName ?? 'WiFi Access' }}
                    </div>

                    <div class="price">
                        {{ $voucher['currency'] }} {{ number_format((float) $voucher['price'], 2) }}
                    </div>

                    <div class="code">{{ $voucher['code'] }}</div>

                    <img class="qr" src="{{ $voucher['qr'] }}" alt="Voucher QR">

                    <div class="instructions">
                        Scan QR to open the WiFi portal. Voucher code will be filled automatically.
                    </div>

                    @if ($voucher['expires_at'])
                        <div class="expiry">
                            Expires: {{ \Illuminate\Support\Carbon::parse($voucher['expires_at'])->format('d/m/Y H:i') }}
                        </div>
                    @endif
                </article>
            @endforeach
        </main>
    @endif
</body>
</html>
