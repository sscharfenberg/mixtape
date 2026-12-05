<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to `config('mixtape.scan.alert_email')` when `app:update` finds more of an area's files
 * gone than one scan may delete on its own (LibraryScanService::MASS_DELETE_MIN_ROWS). The scan
 * kept those rows and applied everything else — but a folder under the area that is a mount or a
 * symlink, and was not there, is the likeliest cause, so it is escalated to an alert (and a
 * non-zero exit) beside the empty-area one.
 */
class LibraryDeletionsWithheld extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{area: string, withheld: int, rows: int}>  $areas  per area: the rows kept, of how many
     */
    public function __construct(
        public array $areas,
        public string $host,
    ) {}

    /** The alert subject, tagged with the app name and the affected host. */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.config('app.name').'] Library scan: deletions withheld on '.$this->host,
        );
    }

    /** Render the plain-text body from the emails.scan-deletions-withheld view. */
    public function content(): Content
    {
        return new Content(text: 'emails.scan-deletions-withheld');
    }
}
