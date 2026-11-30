<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets raised by employers on the employer portal (แก้ไขข้อมูลแรงงาน, ข้อมูลผิด, ปัญหาการใช้งาน, …):
 * one thread per ticket, messages from the employer or from staff (optionally internal notes), attachments
 * on the local disk. Handled in the admin UI (menu เรื่องแจ้งจากนายจ้าง, permissions tickets.*).
 */
class CreateEmployerTicketsTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('employer_tickets')) {
            Schema::create('employer_tickets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('number', 20)->unique();                      // T2611-0001
                $table->unsignedInteger('company_id')->index();
                $table->unsignedBigInteger('company_user_id')->nullable()->index(); // employer who opened it (null = staff view)
                $table->unsignedBigInteger('user_id')->nullable();           // admin user who opened it from the staff view
                $table->unsignedBigInteger('labour_id')->nullable()->index(); // worker the ticket is about (optional)
                $table->string('category', 20);                              // data_fix | data_wrong | document | usage | other
                $table->string('priority', 10)->default('normal');           // low | normal | high
                $table->string('subject', 190);
                $table->string('status', 15)->default('open');               // open | in_progress | waiting | resolved | closed
                $table->unsignedBigInteger('assigned_to')->nullable()->index(); // users.id
                $table->string('last_reply_by', 10)->nullable();             // employer | staff
                $table->timestamp('last_message_at')->nullable();
                $table->boolean('staff_unread')->default(true);              // new employer message not yet seen by staff
                $table->boolean('employer_unread')->default(false);          // new staff reply not yet seen by the employer
                $table->timestamp('resolved_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('employer_ticket_messages')) {
            Schema::create('employer_ticket_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticket_id')->index();
                $table->unsignedBigInteger('company_user_id')->nullable();   // employer author
                $table->unsignedBigInteger('user_id')->nullable();           // staff author
                $table->string('kind', 10)->default('message');             // message | note (staff-only) | status
                $table->text('body');
                $table->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('employer_ticket_files')) {
            Schema::create('employer_ticket_files', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticket_id')->index();
                $table->unsignedBigInteger('message_id')->index();
                $table->string('disk', 20)->default('local');
                $table->string('path', 255);
                $table->string('original_name', 190);
                $table->unsignedBigInteger('size')->default(0);
                $table->string('mime', 100)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('role_permissions')) {
            foreach (['Admin' => ['tickets.view', 'tickets.reply'], 'Member' => ['tickets.view']] as $role => $perms) {
                foreach ($perms as $perm) {
                    if (! DB::table('role_permissions')->where('role_key', $role)->where('permission', $perm)->exists()) {
                        DB::table('role_permissions')->insert(['role_key' => $role, 'permission' => $perm]);
                    }
                }
            }
        }
        Permissions::forget();
    }

    public function down()
    {
        Schema::dropIfExists('employer_ticket_files');
        Schema::dropIfExists('employer_ticket_messages');
        Schema::dropIfExists('employer_tickets');
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', 'like', 'tickets.%')->delete();
        }
        Permissions::forget();
    }
}
