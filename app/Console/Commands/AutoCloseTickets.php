<?php

namespace App\Console\Commands;

use App\Services\Employer\EmployerTickets;
use Illuminate\Console\Command;

/** Closes employer-portal tickets the employer has not answered within TICKET_AUTO_CLOSE_HOURS (default 24). */
class AutoCloseTickets extends Command
{
    protected $signature = 'tickets:auto-close {--dry : List what would be closed without closing}';

    protected $description = 'Close employer tickets that wait for the employer longer than TICKET_AUTO_CLOSE_HOURS';

    public function handle(EmployerTickets $tickets): int
    {
        $hours = EmployerTickets::autoCloseHours();
        if ($hours <= 0) {
            $this->info('Auto-close is off (TICKET_AUTO_CLOSE_HOURS=0).');

            return 0;
        }
        if ($this->option('dry')) {
            foreach ($tickets->autoCloseCandidates() as $t) {
                $this->line($t->number . ' | ' . $t->statusLabel() . ' | last message ' . $t->last_message_at);
            }

            return 0;
        }
        $n = $tickets->autoClose();
        $this->info("Closed {$n} ticket(s) without an employer reply for {$hours} h.");

        return 0;
    }
}
