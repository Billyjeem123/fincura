# Bilpay

Bilpay is a comprehensive fintech application built with Laravel, providing digital wallet services, payment processing, virtual cards, bill payments, flight bookings, and more. It integrates with multiple payment gateways and offers a robust API for seamless financial transactions.

## Features

- **Digital Wallets**: Manage user wallets with support for multiple currencies including NGN and USDT
- **Payment Processing**: Integration with Paystack, Nomba, and other payment gateways
- **Virtual Cards**: Create and manage virtual cards for secure online transactions
- **Bill Payments**: Pay for airtime, data, electricity, and other utilities
- **Flight Bookings**: Search and book flights with integrated payment
- **KYC Verification**: Comprehensive Know Your Customer processes
- **Referral System**: Earn rewards through user referrals
- **Notifications**: Real-time push notifications via Firebase
- **Admin Dashboard**: Full administrative control over the platform
- **API-First**: RESTful API designed for mobile and web integrations

## Tech Stack

- **Backend**: Laravel 10 (PHP 8.1+)
- **Database**: PostgreSQL
- **Frontend**: Vite, Axios
- **Authentication**: Laravel Sanctum
- **Payments**: Paystack, Nomba, SafeHaven
- **Notifications**: Firebase Cloud Messaging
- **OCR**: Tesseract for document processing
- **PDF Generation**: DomPDF
- **Permissions**: Spatie Laravel Permission
- **Caching**: Redis (Predis)
- **Queue**: Laravel Queue system

## Prerequisites

- PHP 8.1 or higher
- Composer
- Node.js and npm
- PostgreSQL
- Redis (optional, for caching)

## Installation

1. **Clone the repository**
   ```bash
   git clone https://github.com/your-repo/bilpay.git
   cd bilpay
   ```

2. **Install PHP dependencies**
   ```bash
   composer install
   ```

3. **Install Node.js dependencies**
   ```bash
   npm install
   ```

4. **Environment Configuration**
   - Copy `.env.example` to `.env`
   - Configure your database, payment gateways, and other services in `.env`

5. **Generate Application Key**
   ```bash
   php artisan key:generate
   ```

6. **Run Migrations**
   ```bash
   php artisan migrate
   ```

7. **Seed the Database (optional)**
   ```bash
   php artisan db:seed
   ```

8. **Build Assets**
   ```bash
   npm run build
   ```

9. **Start the Application**
   ```bash
   php artisan serve
   ```

   For development with hot reload:
   ```bash
   npm run dev
   ```

## Usage

### API Endpoints

The application provides a comprehensive REST API. Key endpoints include:

- **Authentication**: `/api/v1/auth/*`
- **Wallets**: `/api/v1/wallet/*`
- **Payments**: `/api/v1/payment/*`
- **Virtual Cards**: `/api/v1/virtual-cards/*`
- **Bills**: `/api/v1/bills/*`
- **Flights**: `/api/v1/flights/*`
- **KYC**: `/api/v1/kyc/*`

### Webhooks

The application handles webhooks from various payment providers for transaction updates.

### Admin Panel

Access the admin dashboard at `/admin` for managing users, transactions, and platform settings.

## Testing

Run the test suite with PHPUnit:

```bash
php artisan test
```

## Deployment

1. Set up your production environment with the required dependencies
2. Configure environment variables for production
3. Run migrations and seeders
4. Set up queue workers for background processing
5. Configure web server (Apache/Nginx) to serve the Laravel application

## Security

- All sensitive data is encrypted
- API uses token-based authentication
- Input validation and sanitization
- Rate limiting on API endpoints
- Regular security audits recommended

## Contributing

1. Fork the repository
2. Create a feature branch
3. Make your changes
4. Add tests for new features
5. Submit a pull request

## License

This project is licensed under the MIT License - see the LICENSE file for details.

## Support

For support, please contact the development team or create an issue in the repository.