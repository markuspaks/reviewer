<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AssignedPullRequests extends Mailable
{
    use Queueable, SerializesModels;

    protected array $user;

    public function __construct($user)
    {
        $this->user = $user;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: count($this->user['pull_requests']) . ' pull requests waiting for you',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mails.assigned-pull-requests',
            with: ['user' => $this->user],
        );
    }
}
