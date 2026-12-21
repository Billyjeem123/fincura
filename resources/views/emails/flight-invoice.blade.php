<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Flight Booking Invoice</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            line-height: 1.6;
            color: #333;
            max-width: 800px;
            margin: 0 auto;
            padding: 20px;
            background-color: #f4f4f4;
        }
        .invoice-container {
            background-color: #ffffff;
            padding: 30px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .header {
            text-align: center;
            border-bottom: 3px solid #0066cc;
            padding-bottom: 20px;
            margin-bottom: 30px;
        }
        .header h1 {
            color: #0066cc;
            margin: 0;
            font-size: 28px;
        }
        .header p {
            color: #666;
            margin: 5px 0;
        }
        .section {
            margin-bottom: 25px;
        }
        .section-title {
            background-color: #0066cc;
            color: white;
            padding: 10px 15px;
            font-size: 16px;
            font-weight: bold;
            border-radius: 4px;
            margin-bottom: 15px;
        }
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .info-item {
            padding: 10px;
            background-color: #f9f9f9;
            border-radius: 4px;
        }
        .info-label {
            font-weight: bold;
            color: #555;
            font-size: 12px;
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        .info-value {
            color: #333;
            font-size: 14px;
        }
        .flight-card {
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 15px;
            margin-bottom: 15px;
            background-color: #fafafa;
        }
        .flight-route {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 15px;
        }
        .location {
            text-align: center;
            flex: 1;
        }
        .location-code {
            font-size: 24px;
            font-weight: bold;
            color: #0066cc;
        }
        .location-name {
            font-size: 12px;
            color: #666;
        }
        .flight-arrow {
            color: #0066cc;
            font-size: 20px;
            margin: 0 15px;
        }
        .flight-details {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            font-size: 13px;
        }
        .passenger-list {
            background-color: #f9f9f9;
            padding: 15px;
            border-radius: 4px;
        }
        .passenger-item {
            padding: 8px 0;
            border-bottom: 1px solid #e0e0e0;
        }
        .passenger-item:last-child {
            border-bottom: none;
        }
        .price-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        .price-table tr {
            border-bottom: 1px solid #e0e0e0;
        }
        .price-table td {
            padding: 12px;
            font-size: 14px;
        }
        .price-table .label {
            font-weight: bold;
            color: #555;
        }
        .price-table .value {
            text-align: right;
            color: #333;
        }
        .price-table .total-row {
            background-color: #0066cc;
            color: white;
            font-weight: bold;
            font-size: 16px;
        }
        .price-table .total-row td {
            padding: 15px 12px;
        }
        .status-badge {
            display: inline-block;
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }
        .status-success {
            background-color: #d4edda;
            color: #155724;
        }
        .status-confirmed {
            background-color: #cce5ff;
            color: #004085;
        }
        .footer {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 2px solid #e0e0e0;
            text-align: center;
            color: #666;
            font-size: 12px;
        }
        @media (max-width: 600px) {
            .info-grid {
                grid-template-columns: 1fr;
            }
            .flight-details {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
<div class="invoice-container">
    <!-- Header -->
    <div class="header">
        <h1>✈️ Flight Booking Invoice</h1>
        <p>Thank you for booking with us!</p>
    </div>

    <!-- Invoice Details -->
    <div class="section">
        <div class="section-title">Invoice Information</div>
        <div class="info-grid">
            <div class="info-item">
                <div class="info-label">Invoice Number</div>
                <div class="info-value">{{ $data['invoice_number'] }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">PNR Number</div>
                <div class="info-value">{{ $data['pnr_number'] }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">Booking Date</div>
                <div class="info-value">{{ date('F d, Y h:i A', strtotime($data['booking_date'])) }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">Booking Status</div>
                <div class="info-value">
                    <span class="status-badge status-confirmed">{{ $data['booking_status'] }}</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Lead Passenger Details -->
    <div class="section">
        <div class="section-title">Lead Passenger Details</div>
        <div class="info-grid">
            <div class="info-item">
                <div class="info-label">Name</div>
                <div class="info-value">{{ $data['lead_passenger']['name'] }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">Email</div>
                <div class="info-value">{{ $data['lead_passenger']['email'] }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">Phone Number</div>
                <div class="info-value">{{ $data['lead_passenger']['phone'] }}</div>
            </div>
            <div class="info-item">
                <div class="info-label">Address</div>
                <div class="info-value">{{ $data['lead_passenger']['address'] }}</div>
            </div>
        </div>
    </div>

    <!-- Other Passengers -->
    @if(count($data['other_passengers']) > 0)
        <div class="section">
            <div class="section-title">Other Passengers</div>
            <div class="passenger-list">
                @foreach($data['other_passengers'] as $passenger)
                    <div class="passenger-item">{{ $passenger }}</div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Flight Details -->
    <div class="section">
        <div class="section-title">Flight Details</div>
        @foreach($data['flights'] as $index => $flight)
            <div class="flight-card">
                <div style="margin-bottom: 10px;">
                    <strong>Flight {{ $index + 1 }}:</strong> {{ $flight['airline'] }} - {{ $flight['flight_number'] }}
                </div>

                <div class="flight-route">
                    <div class="location">
                        <div class="location-code">{{ $flight['departure_code'] }}</div>
                        <div class="location-name">{{ $flight['departure_location'] }}</div>
                        <div style="margin-top: 8px; font-size: 13px; color: #333;">
                            <div>{{ $flight['departure_date'] }}</div>
                            <div><strong>{{ $flight['departure_time'] }}</strong></div>
                        </div>
                    </div>

                    <div class="flight-arrow">→</div>

                    <div class="location">
                        <div class="location-code">{{ $flight['arrival_code'] }}</div>
                        <div class="location-name">{{ $flight['arrival_location'] }}</div>
                        <div style="margin-top: 8px; font-size: 13px; color: #333;">
                            <div>{{ $flight['arrival_date'] }}</div>
                            <div><strong>{{ $flight['arrival_time'] }}</strong></div>
                        </div>
                    </div>
                </div>

                <div class="flight-details">
                    <div>
                        <div class="info-label">Cabin Class</div>
                        <div>{{ $flight['cabin_class'] }}</div>
                    </div>
                    <div>
                        <div class="info-label">Booking Class</div>
                        <div>{{ $flight['booking_class'] }}</div>
                    </div>
                    <div>
                        <div class="info-label">Airline</div>
                        <div>{{ $flight['airline'] }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <!-- Price Details -->
    <div class="section">
        <div class="section-title">Payment Summary</div>
        <table class="price-table">
            <tr>
                <td class="label">Amount Paid</td>
                <td class="value">{{ $data['price_details']['currency'] }} {{ $data['price_details']['amount_paid'] }}</td>
            </tr>
            <tr>
                <td class="label">Service Charges</td>
                <td class="value">{{ $data['price_details']['currency'] }} {{ $data['price_details']['charges'] }}</td>
            </tr>
            <tr class="total-row">
                <td>TOTAL AMOUNT</td>
                <td style="text-align: right;">{{ $data['price_details']['currency'] }} {{ $data['price_details']['total'] }}</td>
            </tr>
        </table>

        <div style="margin-top: 15px; padding: 12px; background-color: #f9f9f9; border-radius: 4px;">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <div class="info-label">Payment Status</div>
                    <span class="status-badge status-success">{{ $data['price_details']['payment_status'] }}</span>
                </div>
                <div style="text-align: right;">
                    <div class="info-label">Payment Method</div>
                    <p><strong>User Wallet</strong></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <div class="footer">
        <p><strong>Important Information:</strong></p>
        <p>Please arrive at the airport at least 3 hours before departure for international flights and 2 hours for domestic flights.</p>
        <p>Ensure your travel documents are valid and comply with visa requirements.</p>
        <p style="margin-top: 20px;">For assistance, please contact our customer support.</p>
        <p>© {{ date('Y') }} All Rights Reserved</p>
    </div>
</div>
</body>
</html>
