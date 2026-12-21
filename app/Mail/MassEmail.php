<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MassEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * The subject line of the email.
     * @var string
     */
    public $subjectLine;

    /**
     * The body content of the email.
     * @var string
     */
    public $messageBody;

    /**
     * The user object (optional, for personalized emails).
     * @var \App\Models\User
     */
    public $user;

    /**
     * Create a new message instance.
     * @param string $subjectLine
     * @param string $messageBody
     * @param \App\Models\User $user
     * @return void
     */
    public function __construct(string $subjectLine, string $messageBody, $user = null)
    {
        // Set the properties that will be available in the Blade view
        $this->subjectLine = $subjectLine;
        $this->messageBody = $messageBody;
        $this->user = $user;
    }

    /**
     * Get the message envelope.
     * @return \Illuminate\Mail\Mailables\Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    /**
     * Get the message content definition.
     * @return \Illuminate\Mail\Mailables\Content
     */
    public function content(): Content
    {
        return new Content(
            view: 'email.mass_announcement',
            // Pass the data to the email view
            with: [
                'body' => $this->messageBody,
                'user' => $this->user,
            ],
        );
    }

    /**
     * Get the attachments for the message.
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
