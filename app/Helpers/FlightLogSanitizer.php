<?php

namespace App\Helpers;

class FlightLogSanitizer
{
    /**
     * Build a concise, PII-free and secret-free summary of a Wakanow ticketing/booking response.
     */
    public static function summarizeProviderResponse(array $response, ?string $bookingId = null): array
    {
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $statusDetails = is_array($data['BookingStatusDetails'] ?? null) ? $data['BookingStatusDetails'] : [];
        $summary = is_array($data['FlightBookingSummary'] ?? null) ? $data['FlightBookingSummary'] : [];
        $paymentDetails = is_array($data['BookingPaymentDetails'] ?? null) ? $data['BookingPaymentDetails'] : [];
        $travellers = is_array($summary['TravellerDetails'] ?? null) ? $summary['TravellerDetails'] : [];

        $ticketNumbersCount = 0;
        foreach ($travellers as $traveller) {
            if (is_array($traveller) && !empty(trim((string) ($traveller['TicketNumber'] ?? '')))) {
                $ticketNumbersCount++;
            }
        }

        $totalPrice = is_array($paymentDetails['TotalPrice'] ?? null) ? $paymentDetails['TotalPrice'] : [];

        return [
            'booking_id'              => $data['BookingId'] ?? $bookingId,
            'http_status'             => $response['status_code'] ?? null,
            'api_success'             => (bool) ($response['success'] ?? false),
            'pnr'                     => $summary['PnrReferenceNumber'] ?? ($data['PnrNumber'] ?? null),
            'pnr_status'              => $statusDetails['PnrStatus'] ?? null,
            'payment_status'          => $statusDetails['PaymentStatus'] ?? ($paymentDetails['PaymentStatus'] ?? null),
            'booking_status'          => $statusDetails['BookingStatus'] ?? null,
            'ticketing_status'        => $statusDetails['TicketingStatus'] ?? null,
            'ticket_status'           => $summary['TicketStatus'] ?? null,
            'passenger_count'         => count($travellers),
            'issued_ticket_count'     => $ticketNumbersCount,
            'all_passengers_ticketed' => count($travellers) > 0 && $ticketNumbersCount === count($travellers),
            'currency'                => $totalPrice['CurrencyCode'] ?? null,
            'provider_total_amount'   => $totalPrice['Amount'] ?? null,
        ];
    }

    /**
     * Strip sensitive headers such as Set-Cookie, Cookie, and Authorization before any diagnostic logging.
     */
    public static function sanitizeHeaders(array $headers): array
    {
        $blocked = ['set-cookie', 'cookie', 'authorization', 'x-api-key', 'proxy-authorization'];
        $clean = [];

        foreach ($headers as $key => $value) {
            if (in_array(strtolower((string) $key), $blocked, true)) {
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }
}
