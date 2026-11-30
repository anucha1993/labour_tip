<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employer portal 2-step verification (e-mail OTP): the employer can switch it on, the admin can force it.
 * OTP challenges live in company_user_links (purpose "otp") with the hashed code and an attempt counter.
 */
class AddTwoFactorToCompanyUsers extends Migration
{
    public function up()
    {
        if (Schema::hasTable('company_users') && ! Schema::hasColumn('company_users', 'two_factor')) {
            Schema::table('company_users', function (Blueprint $table) {
                $table->boolean('two_factor')->default(false)->after('locale');
                $table->boolean('two_factor_required')->default(false)->after('two_factor');
            });
        }
        if (Schema::hasTable('company_user_links') && ! Schema::hasColumn('company_user_links', 'code')) {
            Schema::table('company_user_links', function (Blueprint $table) {
                $table->string('code', 64)->nullable()->after('token');
                $table->unsignedTinyInteger('attempts')->default(0)->after('code');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('company_users', 'two_factor')) {
            Schema::table('company_users', function (Blueprint $table) {
                $table->dropColumn(['two_factor', 'two_factor_required']);
            });
        }
        if (Schema::hasColumn('company_user_links', 'code')) {
            Schema::table('company_user_links', function (Blueprint $table) {
                $table->dropColumn(['code', 'attempts']);
            });
        }
    }
}
