<?php

namespace App\Mail;

use App\Models\company\EmployerTicket;
use App\Models\company\EmployerTicketMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Ticket notification: to staff when an employer opens / replies (toEmployer = false, link to the admin page),
 * to the employer when staff reply or change the status (toEmployer = true, link to the portal page).
 */
class EmployerTicketMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public EmployerTicket $ticket, public ?EmployerTicketMessage $message, public bool $toEmployer, public string $url, public string $event)
    {
    }

    public function build()
    {
        $prefix = $this->toEmployer ? 'ระบบนายจ้าง' : 'เรื่องแจ้งจากนายจ้าง';

        return $this->subject('[' . $this->ticket->number . '] ' . $this->event . ' – ' . $prefix . ' The Importer 168')
            ->view('emails.employer-ticket');
    }
}
