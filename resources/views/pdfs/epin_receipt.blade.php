<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $epinData['card_network'] }} Epin Cards</title>
    <style>
        @page {
            margin: 10mm;
            size: A4 portrait;
        }

        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            margin: 0;
            padding: 0;
            color: #333;
            background: #fff;
        }

        .header {
            text-align: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 3px solid #ddd;
        }

        .header h1 {
            margin: 0;
            color: #2c3e50;
            font-size: 24px;
            font-weight: bold;
        }

        .cards-container {
            width: 100%;
            margin: 0 auto;
        }

        .card-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 3mm;
        }

        .card-row {
            page-break-inside: avoid;
        }

        /* --- ENHANCED CARD STYLING --- */
        .epin-card {
            width: 58mm;
            height: 40mm;
            border: 2px solid;
            border-radius: 8px;
            padding: 4px;
            position: relative;
            overflow: hidden;
            box-sizing: border-box;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .card-header {
            text-align: center;
            margin-bottom: 3px;
            position: relative;
            z-index: 2;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 3px 6px;
            /* STRONG white background so text shows on ALL networks */
            background: rgba(255,255,255,0.95);
            border-radius: 4px;
            border: 1px solid rgba(0,0,0,0.1);
        }

        .network-name {
            font-size: 14px;
            font-weight: 900;
            text-transform: uppercase;
            /* FORCE black text for all networks */
            color: #000 !important;
            text-shadow: none;
        }

        .card-value {
            font-size: 13px;
            font-weight: 900;
            background: rgba(0,0,0,0.15);
            /* FORCE black text */
            color: #000 !important;
            padding: 2px 8px;
            border-radius: 8px;
            border: 1px solid rgba(0,0,0,0.2);
        }

        .card-body {
            text-align: center;
            z-index: 2;
            position: relative;
            padding: 2px 0;
        }

        .pin-section, .serial-section {
            margin-bottom: 2px;
            padding: 2px 4px;
            border-radius: 4px;
        }

        .label-text {
            font-size: 9px;
            font-weight: 900;
            text-transform: uppercase;
            margin-bottom: 1px;
            letter-spacing: 0.5px;
            text-shadow: none;
            color: #000;
            background: rgba(255,255,255,0.5);
            padding: 1px 4px;
            border-radius: 2px;
            display: inline-block;
        }

        .data-number {
            font-family: 'Courier New', monospace;
            font-size: 13px;
            font-weight: 900;
            background: #fff;
            color: #000;
            padding: 3px 6px;
            border-radius: 4px;
            display: inline-block;
            letter-spacing: 1.5px;
            border: 1px solid rgba(0,0,0,0.2);
        }

        /* --- RECHARGE INSTRUCTION --- */
        .recharge-section {
            margin-top: 4px;
            padding-top: 3px;
            border-top: 2px solid rgba(255,255,255,0.5);
            text-align: center;
        }

        .recharge-instruction {
            font-size: 10px;
            font-weight: 900;
            display: inline-block;
            background: #fff;
            color: #000;
            padding: 3px 8px;
            border-radius: 5px;
            border: 1px solid rgba(0,0,0,0.2);
            letter-spacing: 0.5px;
            text-shadow: none;
        }

        .card-footer {
            position: absolute;
            bottom: 3px;
            right: 5px;
            font-size: 7px;
            font-weight: bold;
            opacity: 1;
            background: rgba(255,255,255,0.8);
            padding: 1px 4px;
            border-radius: 3px;
            color: #000;
        }

        .cut-line {
            text-align: center;
            color: #999;
            font-size: 10px;
            margin: 5px 0;
            font-weight: bold;
        }

        /* ======================================================= */
        /* --- NETWORK-SPECIFIC STYLES (Color & Text Contrast) --- */
        /* ======================================================= */

        /* MTN: Yellow Background */
        .mtn-card {
            background: linear-gradient(135deg, #FFD200 0%, #F7B500 100%);
            border-color: #F7B500;
        }
        .mtn-card .recharge-section {
            border-top-color: rgba(0,0,0,0.2);
        }

        /* Airtel: Red Background */
        .airtel-card {
            background: linear-gradient(135deg, #EC1C24 0%, #C7000B 100%);
            border-color: #C7000B;
        }

        /* Glo: Green Background */
        .glo-card {
            background: linear-gradient(135deg, #56B847 0%, #007A33 100%);
            border-color: #007A33;
        }

        /* 9mobile: Dark Green */
        .nine-mobile-card, .etisalat-card {
            background: linear-gradient(135deg, #006048 0%, #004936 100%);
            border-color: #004936;
        }
    </style>
</head>
<body>

<div class="header">
    <h1>{{ $epinData['card_network'] }} E-PIN Receipt</h1>
</div>

<div class="cards-container">
    <table class="card-table">
        @foreach ($epinData['cards'] as $index => $card)

            @if ($index % 3 == 0)
                <tr class="card-row">
                    @endif

                    <td style="width: 33.3%;">

                        @php
                            $rawNetwork = strtolower($epinData['card_network']);
                            $cssClass = ($rawNetwork == '9mobile') ? 'nine-mobile' : $rawNetwork;
                        @endphp

                        <div class="epin-card {{ $cssClass }}-card">

                            <div class="card-header">
                                <span class="network-name">{{ $epinData['card_network'] }}</span>
                                <span class="card-value">N{{ number_format($epinData['value']) }}</span>
                            </div>

                            <div class="card-body">
                                <div class="pin-section">
                                    <div class="label-text">PIN</div>
                                    <div class="data-number">{{ chunk_split($card['pin'], 4, ' ') }}</div>
                                </div>

                                <div class="serial-section">
                                    <div class="label-text">Serial No.</div>
                                    <div class="data-number" style="font-size: 10px;">{{ $card['serial'] }}</div>
                                </div>

                                <div class="recharge-section">
                                    <div class="label-text">Recharge Instruction</div>
                                    <br>
                                    <div class="recharge-instruction">*311*PIN#</div>
                                </div>
                            </div>

                            <div class="card-footer">
                                {{ $index + 1 }} / {{ $epinData['quantity'] }}
                            </div>
                        </div>
                    </td>

                    @if ($index % 3 == 2 || $index == count($epinData['cards']) - 1)
                </tr>
                @if($index != count($epinData['cards']) - 1)
                    <tr>
                        <td colspan="3" class="cut-line">- - - - - - - ✂ - - - - - - -</td>
                    </tr>
                @endif
            @endif

        @endforeach
    </table>
</div>

</body>
</html>
