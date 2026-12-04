<?php

namespace App\Mail;

use App\Models\PayrollRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Increments coming up": the daily reminder (hrm:increments-remind) to HR and Admin (increments.manage), listing the
 * people newly inside the reminder window. Names, designations and due months only: never a salary figure. Queued after
 * the commit, so a mail failure never undoes the reminder record.
 */
class IncrementsDue extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @param  list<array{name: string, designation: string|null, due_month: string}>  $people */
    public function __construct(public string $recipientName, public array $people)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $count = count($this->people);

        return new Envelope(subject: $count === 1 ? 'An increment is coming up' : "{$count} increments are coming up");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.growth.increments-due', with: [
            'greetName' => LeaveRequestSubmitted::plain($this->recipientName),
            'lines' => array_map(fn (array $p) => LeaveRequestSubmitted::plain($p['name'])
                .($p['designation'] !== null && $p['designation'] !== '' ? ', '.LeaveRequestSubmitted::plain($p['designation']) : '')
                .': '.PayrollRun::monthLabel($p['due_month']), $this->people),
            'url' => url(route('growth.increments.index', [], false)),
        ]);
    }
}
