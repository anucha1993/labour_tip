<?php

namespace App\Mail;

use App\Models\company\CompanyUser;
use App\Models\company\CompanyUserLink;
use App\Services\Employer\EmployerAccounts;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Invite ("set your password") or password-reset e-mail for an employer-portal account. */
class EmployerLink extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public CompanyUser $user, public string $purpose, public string $url)
    {
    }

    public function build()
    {
        $company = optional($this->user->company)->company_name ?: 'บริษัทของคุณ';
        $subject = $this->purpose === CompanyUserLink::INVITE
            ? 'บัญชีระบบแรงงานสำหรับ ' . $company . ' – ตั้งรหัสผ่านเพื่อเริ่มใช้งาน'
            : 'ตั้งรหัสผ่านใหม่ – ระบบแรงงาน ' . $company;

        return $this->subject($subject)->view('emails.employer-link', [
            'company' => $company,
            'hours' => $this->purpose === CompanyUserLink::INVITE ? EmployerAccounts::INVITE_HOURS : EmployerAccounts::RESET_HOURS,
            'portal' => EmployerAccounts::portalUrl(),
        ]);
    }
}
