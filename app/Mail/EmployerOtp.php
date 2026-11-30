<?php

namespace App\Mail;

use App\Models\company\CompanyUser;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** One-time code for the employer portal's 2-step login. */
class EmployerOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public CompanyUser $user, public string $code, public int $minutes)
    {
    }

    public function build()
    {
        return $this->subject('รหัสยืนยัน ' . $this->code . ' – ระบบนายจ้าง The Importer 168')
            ->view('emails.employer-otp');
    }
}
