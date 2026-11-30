<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employer portal (employer.importer168.com): accounts that employers log in with, their API tokens,
 * one-time links (invite / password reset) and the access log. Accounts are managed only from this
 * admin system (menu บริษัท → บัญชีนายจ้าง, permission company.portal_users).
 */
class CreateCompanyUsersTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('company_users')) {
            Schema::create('company_users', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id')->index();
                $table->string('name', 150);
                $table->string('email', 190)->unique();
                $table->string('password')->nullable();          // null until the invite link is used
                $table->string('role', 10)->default('staff');    // owner | staff
                $table->string('status', 10)->default('enable'); // enable | disable
                $table->string('locale', 5)->default('th');
                $table->unsignedSmallInteger('failed_logins')->default(0);
                $table->timestamp('locked_until')->nullable();
                $table->timestamp('last_login_at')->nullable();
                $table->string('last_login_ip', 45)->nullable();
                $table->string('invited_by', 150)->nullable();
                $table->timestamp('password_set_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('company_user_links')) {
            Schema::create('company_user_links', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_user_id')->index();
                $table->string('purpose', 10);                   // invite | reset
                $table->string('token', 64)->unique();           // sha256 of the plain token in the e-mail
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('employer_tokens')) {
            Schema::create('employer_tokens', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_user_id')->nullable()->index(); // null for staff tokens (see 000002)
                $table->string('token', 64)->unique();           // sha256 of the bearer token
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('employer_access_logs')) {
            Schema::create('employer_access_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_user_id')->nullable()->index(); // null for staff (see 000002)
                $table->unsignedInteger('company_id')->index();
                $table->unsignedBigInteger('labour_id')->nullable()->index();
                $table->string('action', 30);                    // login | view_worker | download | report | ...
                $table->string('detail', 190)->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Admin manages employer accounts by default (like the other company rights).
        if (Schema::hasTable('role_permissions') && ! DB::table('role_permissions')->where('role_key', 'Admin')->where('permission', 'company.portal_users')->exists()) {
            DB::table('role_permissions')->insert(['role_key' => 'Admin', 'permission' => 'company.portal_users']);
        }
        Permissions::forget();
    }

    public function down()
    {
        Schema::dropIfExists('employer_access_logs');
        Schema::dropIfExists('employer_tokens');
        Schema::dropIfExists('company_user_links');
        Schema::dropIfExists('company_users');
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', 'company.portal_users')->delete();
        }
        Permissions::forget();
    }
}
