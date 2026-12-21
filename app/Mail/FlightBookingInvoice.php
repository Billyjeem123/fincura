<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class FlightBookingInvoice extends Mailable
{
    use Queueable, SerializesModels;

    public $invoiceData;

    /**
     * Create a new message instance.
     */
    public function __construct($invoiceData)
    {
        $this->invoiceData = $invoiceData;
    }

    /**
     * Build the message.
     */
    public function build(): FlightBookingInvoice
    {
        return $this->subject('Flight Booking Invoice - ' . $this->invoiceData['invoice_number'])
            ->view('emails.flight-invoice')
            ->with('data', $this->invoiceData);
    }
}
