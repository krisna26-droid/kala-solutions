@php
    $money = fn (int $minor): string => number_format($minor, 0, ',', '.');
    $issuer = $doc['issuer'];
    $billTo = $doc['bill_to'];
    $res = $doc['reservation'];
    $totals = $doc['totals'];
    $cur = $doc['currency'];
    $isReceipt = ($doc['kind'] ?? 'invoice') === 'receipt';
    $number = $doc['number'] ?? null;
    $void = $doc['void'] ?? null;
    $forEmail = $forEmail ?? false;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $isReceipt ? 'Kuitansi' : 'Invoice' }} {{ $number ?? $doc['folio_number'] }} · {{ $issuer['name'] }}</title>
    <style>
        @page { size: A4; margin: 14mm; }
        * { box-sizing: border-box; }
        body { font-family: "Helvetica Neue", Arial, sans-serif; color: #1f2937; margin: 0; padding: 32px; background: #f4f4f2; font-size: 12px; line-height: 1.45; }
        .sheet { position: relative; max-width: 820px; margin: 0 auto; background: #fff; padding: 40px 44px; border: 1px solid #e5e3dc; border-radius: 8px; overflow: hidden; }
        .top { display: flex; justify-content: space-between; gap: 24px; padding-bottom: 18px; border-bottom: 2px solid #18181b; }
        .issuer { display: flex; gap: 14px; align-items: flex-start; }
        .logo { max-height: 64px; max-width: 180px; object-fit: contain; }
        .issuer-name { font-size: 17px; font-weight: 700; color: #18181b; }
        .issuer-lines { color: #52525b; font-size: 11px; margin-top: 3px; }
        .doc { text-align: right; }
        .doc-title { font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #18181b; }
        .doc-sub { font-size: 10px; letter-spacing: 0.08em; color: #71717a; text-transform: uppercase; }
        .doc-meta { margin-top: 8px; color: #3f3f46; font-size: 11px; }
        .parties { display: flex; justify-content: space-between; gap: 24px; margin: 22px 0; }
        .label { color: #71717a; font-size: 10px; text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 3px; }
        .strong { font-weight: 700; font-size: 13px; color: #18181b; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        th { text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: 0.06em; color: #52525b; padding: 8px 6px; border-bottom: 1px solid #d4d4d8; }
        td { padding: 8px 6px; border-bottom: 1px solid #ececea; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .type { display: block; color: #71717a; font-size: 10px; }
        .summary { display: flex; justify-content: space-between; gap: 24px; align-items: flex-start; }
        .tax-note { color: #52525b; font-size: 11px; }
        .totals { width: 320px; }
        .totals div { display: flex; justify-content: space-between; padding: 5px 0; }
        .totals .grand { font-weight: 800; font-size: 14px; border-top: 2px solid #18181b; margin-top: 6px; padding-top: 9px; }
        .footer { margin-top: 28px; padding-top: 14px; border-top: 1px solid #e4e4e7; color: #52525b; font-size: 11px; }
        .made-by { margin-top: 10px; color: #a1a1aa; font-size: 10px; }
        .void-banner { margin-bottom: 18px; padding: 10px 12px; border: 2px solid #b91c1c; color: #b91c1c; border-radius: 6px; font-weight: 700; }
        .void-mark { position: absolute; top: 40%; left: 50%; transform: translate(-50%, -50%) rotate(-24deg); font-size: 110px; font-weight: 900; color: rgba(185, 28, 28, 0.12); letter-spacing: 0.1em; pointer-events: none; }
        .actions { max-width: 820px; margin: 0 auto 14px; text-align: right; }
        .btn { background: #18181b; color: #fff; border: none; padding: 9px 16px; border-radius: 6px; font-weight: 600; cursor: pointer; font-size: 12px; }
        @media print {
            body { background: #fff; padding: 0; }
            .sheet { border: none; border-radius: 0; padding: 0; max-width: none; }
            .actions { display: none; }
            tr { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
    @unless($forEmail)
        <div class="actions">
            <button class="btn" type="button" onclick="window.print()">Cetak / Simpan PDF · Print / Save as PDF</button>
        </div>
    @endunless

    <div class="sheet">
        @if($void)
            <div class="void-mark" aria-hidden="true">BATAL</div>
            <div class="void-banner">BATAL / VOID · {{ $void['at'] }} · {{ $void['reason'] }}</div>
        @endif

        <div class="top">
            <div class="issuer">
                @if($logoDataUri)
                    <img class="logo" src="{{ $logoDataUri }}" alt="{{ $issuer['name'] }}">
                @endif
                <div>
                    <div class="issuer-name">{{ $issuer['name'] }}</div>
                    <div class="issuer-lines">
                        @if($issuer['trade_name'])<div>{{ $issuer['trade_name'] }}</div>@endif
                        @if($issuer['address'])<div>{!! nl2br(e($issuer['address'])) !!}</div>@endif
                        @if($issuer['phone'] || $issuer['email'])
                            <div>{{ collect([$issuer['phone'], $issuer['email']])->filter()->implode(' · ') }}</div>
                        @endif
                        @if($issuer['tax_id'])<div>NPWP: {{ $issuer['tax_id'] }}</div>@endif
                    </div>
                </div>
            </div>
            <div class="doc">
                @if($isReceipt)
                    <div class="doc-title">KUITANSI</div>
                    <div class="doc-sub">Receipt</div>
                @else
                    <div class="doc-title">INVOICE</div>
                    <div class="doc-sub">Tagihan · TAX INVOICE</div>
                @endif
                <div class="doc-meta">
                    @if($number)
                        <div>No. invoice: <strong>{{ $number }}</strong></div>
                        <div>Tanggal terbit / Issued: {{ $doc['issued_at'] }}</div>
                    @else
                        <div>Tanggal cetak / Printed: {{ now($doc['timezone'])->format('d/m/Y H:i') }}</div>
                    @endif
                    <div>No. folio: <strong>{{ $doc['folio_number'] }}</strong></div>
                </div>
            </div>
        </div>

        <div class="parties">
            <div>
                <div class="label">Ditagihkan kepada / Billed to</div>
                <div class="strong">{{ $billTo['name'] }}</div>
                @if($billTo['address'])<div>{!! nl2br(e($billTo['address'])) !!}</div>@endif
                @if($billTo['tax_id'])<div>NPWP: {{ $billTo['tax_id'] }}</div>@endif
                @if($billTo['email'])<div>{{ $billTo['email'] }}</div>@endif
            </div>
            <div style="text-align: right;">
                @if($res)
                    <div class="label">Reservasi / Reservation</div>
                    <div>Kode / Code: <strong>{{ $res['code'] }}</strong></div>
                    <div>{{ $res['check_in'] }} &ndash; {{ $res['check_out'] }}</div>
                    @if($res['rooms'] !== '')<div>Kamar / Room: {{ $res['rooms'] }}</div>@endif
                @else
                    <div class="label">Akun / Account</div>
                    <div><strong>{{ $billTo['name'] }}</strong></div>
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width: 82px;">Tanggal / Date</th>
                    <th>Keterangan / Description</th>
                    <th class="num" style="width: 130px;">Jumlah ({{ $cur }})</th>
                </tr>
            </thead>
            <tbody>
                @foreach($doc['lines'] as $line)
                    <tr>
                        <td>{{ $line['date'] }}</td>
                        <td>
                            {{ $line['description'] }}
                            <span class="type">{{ $line['label'] }}</span>
                        </td>
                        <td class="num">{{ $money((int) $line['amount_minor']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="summary">
            <div class="tax-note">
                @if(count($doc['tax_summary']) > 0)
                    <div class="label">Termasuk dalam tagihan / Included in charges</div>
                    @foreach($doc['tax_summary'] as $tax)
                        <div>{{ $tax['label'] }}: {{ $cur }} {{ $money((int) $tax['amount_minor']) }}</div>
                    @endforeach
                @endif
            </div>
            <div class="totals">
                <div><span>Total tagihan / Total charges</span><span class="num">{{ $cur }} {{ $money((int) $totals['charges']) }}</span></div>
                <div><span>Dibayar / Paid</span><span class="num">- {{ $cur }} {{ $money((int) $totals['payments']) }}</span></div>
                <div class="grand">
                    @if($totals['balance'] < 0)
                        <span>Kredit tamu / Guest credit</span><span class="num">{{ $cur }} {{ $money(abs((int) $totals['balance'])) }}</span>
                    @else
                        <span>{{ $isReceipt ? 'Lunas / Paid in full' : 'Sisa tagihan / Balance due' }}</span><span class="num">{{ $cur }} {{ $money((int) $totals['balance']) }}</span>
                    @endif
                </div>
            </div>
        </div>

        @if($issuer['footer'])
            <div class="footer">{!! nl2br(e($issuer['footer'])) !!}</div>
        @endif
        <div class="made-by">Dibuat dengan Kala PMS · {{ $issuer['code'] }}</div>
    </div>
</body>
</html>
