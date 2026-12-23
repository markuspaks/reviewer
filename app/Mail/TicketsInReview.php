<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TicketsInReview extends Mailable
{
    use Queueable, SerializesModels;

    protected array $user;

    /**
     * @param array $user workspace member with the tickets, see Bitbucket::getUsersWithTicketsInReview()
     */
    public function __construct(array $user)
    {
        $this->user = $user;
    }

    public function envelope(): Envelope
    {
        $count = count($this->user['tickets']);

        return new Envelope(
            subject: $count . ($count === 1 ? ' ticket' : ' tickets') . ' in review waiting for you',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mails.tickets-in-review',
            with: ['user' => $this->user],
        );
    }
}
