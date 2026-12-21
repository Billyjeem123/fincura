<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body {
            font-family: Arial, sans-serif;
            line-height: 1.6;
            color: #333;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            padding: 20px;
        }
        .header {
            background: #667eea;
            color: white;
            padding: 20px;
            text-align: center;
            border-radius: 5px 5px 0 0;
        }
        .content {
            background: #f9f9f9;
            padding: 20px;
            border-radius: 0 0 5px 5px;
        }
        .highlight {
            background: #e8f4fd;
            padding: 15px;
            border-left: 4px solid #667eea;
            margin: 15px 0;
        }
        .footer {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #ddd;
            font-size: 12px;
            color: #666;
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>Epin Purchase Successful! 🎉</h1>
    </div>

    <div class="content">
        <p>Hello <strong>{{ $user->name }}</strong>,</p>

        <p>Your {{ $epinData['card_network'] }} epin purchase has been completed successfully!</p>

        <div class="highlight">
            <h3>Purchase Details:</h3>
            <ul>
                <li><strong>Network:</strong> {{ $epinData['card_network'] }}</li>
                <li><strong>Value per card:</strong> ₦{{ number_format($epinData['value']) }}</li>
                <li><strong>Quantity:</strong> {{ $epinData['quantity'] }} cards</li>
                <li><strong>Total Amount:</strong> ₦{{ number_format($epinData['value'] * $epinData['quantity']) }}</li>
                <li><strong>Transaction ID:</strong> {{ $epinData['trxid'] }}</li>
            </ul>
        </div>

        <p>Your epin cards are attached as a PDF document. Each card is designed to be cut out individually and contains:</p>
        <ul>
            <li>PIN Number</li>
            <li>Serial Number</li>
            <li>Network Name</li>
            <li>Card Value</li>
        </ul>

        <div class="highlight">
            <h4>📋 Instructions:</h4>
            <ol>
                <li>Print the attached PDF on standard A4 paper</li>
                <li>Cut along the dashed lines to separate individual cards</li>
                <li>Keep your cards secure and confidential</li>
                <li>Use the appropriate recharge code for {{ $epinData['card_network'] }} to redeem</li>
            </ol>
        </div>

        <p>If you experience any issues with your purchase, please contact our support team with your transaction ID: <strong>{{ $epinData['trxid'] }}</strong></p>

        <p>Thank you for choosing our service!</p>

        <p>Best regards,<br>
            <strong>The Epin Team</strong></p>
    </div>

    <div class="footer">
        <p>This is an automated email. Please do not reply to this message.</p>
        <p>For support inquiries, please contact us through our official channels.</p>
    </div>
</div>
</body>
</html>
