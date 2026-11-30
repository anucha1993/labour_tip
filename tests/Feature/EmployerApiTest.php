<?php

namespace Tests\Feature;

use App\Mail\EmployerLink;
use App\Mail\EmployerOtp;
use App\Models\company\CompanyUser;
use App\Models\company\CompanyUserLink;
use App\Models\company\EmployerAccessLog;
use App\Models\company\EmployerTicket;
use App\Models\company\EmployerToken;
use App\Mail\EmployerTicketMail;
use Illuminate\Http\UploadedFile;
use App\Models\labour\LabourDocument;
use App\Models\labour\LabourModel;
use App\Models\User;
use App\Support\Permissions;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Employer portal: accounts managed in the admin UI (บัญชีนายจ้าง) and the JSON API the employer
 * portal consumes (/api/portal/employer/*), on an in-memory SQLite database.
 */
class EmployerApiTest extends TestCase
{
    private const KEY = 'portal-test-key';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.testing_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'testing_sqlite']);
        config(['services.portal.key' => self::KEY, 'app.url' => 'http://admin.test', 'services.employer.url' => 'https://employer.test']);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.com', 'mail.from.address' => 'noreply@example.com']);
        DB::purge('testing_sqlite');
        Cache::flush();
        LabourDocument::forgetTableReady();
        CompanyUser::forgetTableReady();
        Permissions::forget();
        URL::forceRootUrl('http://admin.test');
        Carbon::setTestNow('2026-11-30 10:00:00');
        Mail::fake();

        Schema::create('labour', function (Blueprint $t) {
            $t->bigIncrements('labour_id');
            foreach ((new LabourModel)->getFillable() as $col) {
                $t->string($col)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('labour_documents', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('labour_id'); $t->string('name'); $t->string('disk'); $t->string('path');
            $t->string('original_name')->nullable(); $t->unsignedBigInteger('size')->nullable(); $t->string('mime')->nullable();
            $t->string('legacy_column')->nullable(); $t->integer('sort_order')->default(0); $t->unsignedBigInteger('uploaded_by')->nullable(); $t->timestamps();
        });
        Schema::create('company', function (Blueprint $t) { $t->increments('company_id'); $t->string('company_name'); $t->string('company_name_en')->nullable(); $t->string('company_type')->nullable(); $t->string('company_tax')->nullable(); $t->string('company_phone')->nullable(); $t->string('company_email')->nullable(); $t->string('company_contact_sale')->nullable(); $t->string('company_address')->nullable(); $t->string('company_province')->nullable(); $t->string('company_amphur')->nullable(); $t->string('company_district')->nullable(); $t->string('company_status')->default('enable'); $t->string('updated_by')->nullable(); $t->string('created_by')->nullable(); $t->timestamps(); });
        Schema::create('agency', function (Blueprint $t) { $t->increments('agency_id'); $t->string('agency_name'); });
        Schema::create('nationality', function (Blueprint $t) { $t->increments('id'); $t->string('code'); $t->string('name_th'); });
        Schema::create('settings', function (Blueprint $t) { $t->increments('set_id'); $t->string('set_name'); $t->integer('set_expire'); });
        Schema::create('provinces', function (Blueprint $t) { $t->increments('id'); $t->string('name_th'); $t->string('name_en'); });
        Schema::create('amphures', function (Blueprint $t) { $t->increments('id'); $t->string('name_th'); $t->string('name_en'); $t->integer('province_id'); });
        Schema::create('districts', function (Blueprint $t) { $t->increments('id'); $t->string('name_th'); $t->string('name_en'); $t->integer('amphure_id'); });
        Schema::create('action_logs', function (Blueprint $t) { $t->bigIncrements('id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('action_type'); $t->string('model_type'); $t->unsignedBigInteger('model_id'); $t->text('old_values')->nullable(); $t->text('new_values')->nullable(); $t->timestamp('created_at')->nullable(); });
        Schema::create('users', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->string('name'); $t->string('email')->unique(); $t->string('password')->nullable();
            $t->string('type')->default('Member'); $t->string('status')->default('enable'); $t->string('avatar')->nullable(); $t->rememberToken(); $t->timestamps();
        });
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_30_000001_create_company_users_tables.php', '--force' => true]);
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_30_000002_add_staff_to_employer_tables.php', '--force' => true]);
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_30_000003_add_two_factor_to_company_users.php', '--force' => true]);
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_30_000004_create_employer_tickets_tables.php', '--force' => true]);
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_30_000005_create_employer_ticket_labours_table.php', '--force' => true]);
        CompanyUser::forgetTableReady();
        EmployerTicket::forgetTableReady();
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('r2');
        config(['filesystems.ticket_files_disk' => 'r2', 'filesystems.disks.r2.bucket' => 'test-bucket']);
        config(['filesystems.labour_documents_disk' => 'public']);

        DB::table('nationality')->insert([['code' => 'myanmar', 'name_th' => 'พม่า'], ['code' => 'lao', 'name_th' => 'ลาว']]);
        DB::table('company')->insert([
            ['company_id' => 1, 'company_name' => 'แสงลินฟู้ดส์', 'company_name_en' => 'Saeng Lin Foods', 'company_phone' => '02-111-1111'],
            ['company_id' => 2, 'company_name' => 'บริษัท บี จำกัด', 'company_name_en' => null, 'company_phone' => null],
        ]);
        DB::table('settings')->insert([['set_name' => 'visa', 'set_expire' => 90], ['set_name' => 'work', 'set_expire' => 30], ['set_name' => 'ninety', 'set_expire' => 15], ['set_name' => 'passport', 'set_expire' => 90]]);

        $this->labour(['labour_fullname' => 'MYO MIN AUNG', 'labour_passport_number' => 'AA1234567', 'company_id' => 1, 'labour_visa_date_end' => '2026-12-20', 'labour_workpremit_date_end' => '2027-02-10', 'labour_passport_date_end' => '2026-11-01', 'labour_day90_date_end' => '2026-12-05']);
        $this->labour(['labour_fullname' => 'ZIN MAR', 'labour_passport_number' => 'AA2222222', 'company_id' => 1, 'labour_nationality' => 'lao', 'labour_sex' => 'female', 'labour_visa_date_end' => '2027-06-01']);
        $this->labour(['labour_fullname' => 'OLD GUY', 'labour_passport_number' => 'AA3333333', 'company_id' => 1, 'labour_status_job' => 'resign', 'labour_resing_date' => '2026-01-01']);
        $this->labour(['labour_fullname' => 'OTHER CO', 'labour_passport_number' => 'BB0000001', 'company_id' => 2, 'labour_visa_date_end' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CompanyUser::forgetTableReady();
        EmployerTicket::forgetTableReady();
        LabourDocument::forgetTableReady();
        Permissions::forget();
        parent::tearDown();
    }

    private function labour(array $attrs): LabourModel
    {
        return LabourModel::create($attrs + [
            'labour_prefix' => 'Mr', 'labour_sex' => 'male', 'labour_nationality' => 'myanmar', 'labour_birthday' => '1997-12-06',
            'labour_status' => 'enable', 'labour_status_job' => 'job', 'labour_jobdate_start' => '2025-01-15',
        ]);
    }

    private function admin(string $type = 'MasterAdmin'): User
    {
        $u = new User(['name' => 'Admin Tester', 'email' => 'admin@test.local', 'type' => $type, 'status' => 'enable']);
        $u->id = 1;

        return $u;
    }

    private function api(array $headers = [])
    {
        return $this->withHeaders(['X-Portal-Key' => self::KEY, 'Accept' => 'application/json'] + $headers);
    }

    /** An account that already set its password, plus a live token. */
    private function employer(string $email = 'hr@saenglin.test', int $company = 1): array
    {
        $user = CompanyUser::create(['company_id' => $company, 'name' => 'HR One', 'email' => $email, 'role' => 'staff', 'status' => 'enable', 'password' => bcrypt('secret123'), 'invited_by' => 'Admin Tester']);
        $user->password_set_at = now();
        $user->save();
        $token = $this->api()->postJson('/api/portal/employer/login', ['email' => $email, 'password' => 'secret123'])->assertOk()->json('token');

        return [$user, $token];
    }

    public function test_admin_invites_an_employer_who_sets_a_password_from_the_mailed_link_and_logs_in()
    {
        $this->assertTrue(Permissions::has('Admin', 'company.portal_users'));
        $this->assertFalse(Permissions::has('Member', 'company.portal_users'));

        // page + invite (MasterAdmin)
        $this->actingAs($this->admin())->get('/company/1/portal-users')->assertOk()->assertSee('ยังไม่มีบัญชีนายจ้างของบริษัทนี้')->assertSee('employer.test');
        $this->actingAs($this->admin())->post('/company/1/portal-users', ['name' => 'คุณสมศรี', 'email' => 'HR@SaengLin.test', 'role' => 'owner'])
            ->assertRedirect(route('company.users.index', 1));
        $user = CompanyUser::firstOrFail();
        $this->assertSame(['hr@saenglin.test', 'owner', 1, 'Admin Tester'], [$user->email, $user->role, (int) $user->company_id, $user->invited_by]);
        $this->assertFalse($user->hasPassword());
        $this->assertSame('พม่า', (string) DB::table('nationality')->where('code', 'myanmar')->value('name_th'));
        $this->actingAs($this->admin())->get('/company/1/portal-users')->assertOk()->assertSee('คุณสมศรี')->assertSee('รอตั้งรหัส');

        // the invite mail carries a one-time link to the employer portal
        $link = CompanyUserLink::firstOrFail();
        $this->assertSame(CompanyUserLink::INVITE, $link->purpose);
        Mail::assertSent(EmployerLink::class, function (EmployerLink $m) use ($user) {
            return $m->hasTo($user->email) && $m->purpose === 'invite' && str_starts_with($m->url, 'https://employer.test/password/set/');
        });
        $plain = null;
        Mail::assertSent(EmployerLink::class, function (EmployerLink $m) use (&$plain) { $plain = basename($m->url); return true; });

        // cannot log in before the password exists; a bad link is refused; the good link sets the password once
        $this->api()->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'whatever1'])->assertStatus(422)->assertJsonPath('message', 'password_not_set');
        $this->api()->postJson('/api/portal/employer/password/set', ['token' => 'nope', 'password' => 'Secret123!'])->assertStatus(422)->assertJsonPath('message', 'link_invalid');
        $this->api()->postJson('/api/portal/employer/password/set', ['token' => $plain, 'password' => 'short'])->assertStatus(422);
        $this->api()->postJson('/api/portal/employer/password/set', ['token' => $plain, 'password' => 'Secret123!'])->assertOk()->assertJsonPath('company.name', 'แสงลินฟู้ดส์');
        $this->api()->postJson('/api/portal/employer/password/set', ['token' => $plain, 'password' => 'Secret123!'])->assertStatus(422);

        // login → token; wrong password; the shared key is still required
        $res = $this->api()->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'Secret123!'])->assertOk();
        $res->assertJsonPath('user.role', 'owner')->assertJsonPath('company.id', 1);
        $token = $res->json('token');
        $this->assertSame(1, EmployerToken::count());
        $this->api()->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'wrong'])->assertStatus(422)->assertJsonPath('message', 'invalid_credentials');
        $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'Secret123!'])->assertStatus(401); // no shared key
        $this->api()->getJson('/api/portal/employer/me')->assertStatus(401);
        $this->api(['X-Employer-Token' => $token])->getJson('/api/portal/employer/me')->assertOk()->assertJsonPath('user.email', 'hr@saenglin.test');
        $this->assertSame(['password', 'login'], EmployerAccessLog::orderBy('id')->pluck('action')->all());

        // logout kills the token
        $this->api(['X-Employer-Token' => $token])->postJson('/api/portal/employer/logout')->assertOk();
        $this->api(['X-Employer-Token' => $token])->getJson('/api/portal/employer/me')->assertStatus(401);
    }

    public function test_the_api_only_shows_the_employers_own_workers()
    {
        [$user, $token] = $this->employer();
        $h = ['X-Employer-Token' => $token];

        // dashboard: 2 working, 1 resigned; visa due within 90 days = MYO (2026-12-20), passport overdue = MYO
        $d = $this->api($h)->getJson('/api/portal/employer/dashboard')->assertOk()->json();
        $this->assertSame(['total' => 3, 'job' => 2, 'resign' => 1, 'escape' => 0], array_intersect_key($d['summary'], array_flip(['total', 'job', 'resign', 'escape'])));
        $this->assertSame(1, $d['expiring']['visa']['count']);
        $this->assertSame(90, $d['expiring']['visa']['within_days']);
        $this->assertSame(1, $d['overdue']['passport']['count']);
        $this->assertSame(1, $d['expiring']['ninety']['count']);
        $this->assertCount(6, $d['timeline']['labels']);
        $this->assertSame('แสงลินฟู้ดส์', $d['company']['name']);

        // list: working by default, other company never included, filters and sort
        $w = $this->api($h)->getJson('/api/portal/employer/workers')->assertOk()->json();
        $this->assertSame(2, $w['total']);
        $this->assertSame(['MYO MIN AUNG', 'ZIN MAR'], array_column($w['workers'], 'name'));
        $this->assertSame('ลาว', $w['workers'][1]['nationality_th']);
        $this->assertSame('expired', $w['workers'][0]['passport']['level']);
        $this->assertSame(3, $this->api($h)->getJson('/api/portal/employer/workers?status=all')->json('total'));
        $this->assertSame(['OLD GUY'], array_column($this->api($h)->getJson('/api/portal/employer/workers?status=resign')->json('workers'), 'name'));
        $this->assertSame(['MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?expiring=visa&within=30')->json('workers'), 'name'));
        $this->assertSame(['MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?expired=passport')->json('workers'), 'name'));
        $this->assertSame(['ZIN MAR'], array_column($this->api($h)->getJson('/api/portal/employer/workers?q=AA2222')->json('workers'), 'name'));
        $this->assertSame(['ZIN MAR', 'MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?sort=visa_end&dir=desc')->json('workers'), 'name'));
        $this->assertSame(0, $this->api($h)->getJson('/api/portal/employer/workers?q=OTHER')->json('total'));
        $this->assertSame(['ZIN MAR'], array_column($this->api($h)->getJson('/api/portal/employer/workers?nationality[]=lao')->json('workers'), 'name'));
        $this->assertSame(['ZIN MAR'], array_column($this->api($h)->getJson('/api/portal/employer/workers?sex=female')->json('workers'), 'name'));
        $this->assertSame(['MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?date_field=visa_end&date_from=2026-12-01&date_to=2026-12-31')->json('workers'), 'name'));
        $this->assertSame(['MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?expiring=all&within=30')->json('workers'), 'name'));
        $this->assertSame(['MYO MIN AUNG'], array_column($this->api($h)->getJson('/api/portal/employer/workers?expired=all')->json('workers'), 'name'));
        $facets = $this->api($h)->getJson('/api/portal/employer/workers')->json('facets');
        $this->assertSame(['myanmar', 'lao'], array_column($facets['nationalities'], 'code'));
        $this->assertSame(['job' => 2, 'resign' => 1, 'escape' => 0, 'all' => 3], $facets['status_counts']);
        $p = $this->api($h)->getJson('/api/portal/employer/workers?per_page=1&page=2')->json();
        $this->assertSame([2, 2, 1], [$p['last_page'], $p['page'], count($p['workers'])]);

        // detail: own worker ok (agency hidden), someone else's 404, document link signed on the admin domain
        $myo = LabourModel::where('labour_passport_number', 'AA1234567')->firstOrFail();
        $other = LabourModel::where('labour_passport_number', 'BB0000001')->firstOrFail();
        $prof = $this->api($h)->getJson('/api/portal/employer/workers/' . $myo->labour_id)->assertOk()->json('profile');
        $this->assertSame('AA1234567', $prof['passport_number']);
        $this->assertArrayNotHasKey('agency', $prof);
        $this->api($h)->getJson('/api/portal/employer/workers/' . $other->labour_id)->assertStatus(404);

        Storage::disk('public')->put('AA1234567/passport.pdf', '%PDF-1.4');
        $doc = $myo->documents()->create(['name' => 'Passport', 'disk' => 'public', 'path' => 'AA1234567/passport.pdf', 'original_name' => 'passport.pdf', 'size' => 8, 'mime' => 'application/pdf']);
        $link = $this->api($h)->getJson('/api/portal/employer/workers/' . $myo->labour_id . '/documents/' . $doc->id . '/link')->assertOk()->json();
        $this->assertStringStartsWith('http://admin.test/portal-file/' . $myo->labour_id . '/' . $doc->id . '?', $link['url']);
        $this->get($link['url'])->assertOk()->assertHeader('Access-Control-Allow-Origin', rtrim(config('services.employer.url'), '/'));
        $this->api($h)->getJson('/api/portal/employer/workers/' . $other->labour_id . '/documents/' . $doc->id . '/link')->assertStatus(404);
        // every document in the profile carries a signed preview link (thumbnails / preview panel need no extra call)
        $docs = $this->api($h)->getJson('/api/portal/employer/workers/' . $myo->labour_id)->json('profile.documents');
        $this->assertStringStartsWith('http://admin.test/portal-file/' . $myo->labour_id . '/' . $doc->id . '?', $docs[0]['preview_url']);
        $this->get($docs[0]['preview_url'])->assertOk();

        // zip of chosen files: unknown keys dropped, signed stream on the admin domain, other company's worker 404
        Storage::disk('public')->put('AA1234567/visa.pdf', '%PDF-1.4 visa');
        $visa = $myo->documents()->create(['name' => 'Visa', 'disk' => 'public', 'path' => 'AA1234567/visa.pdf', 'original_name' => 'visa.pdf', 'size' => 13, 'mime' => 'application/pdf']);
        $zip = $this->api($h)->postJson('/api/portal/employer/workers/' . $myo->labour_id . '/zip', ['keys' => [(string) $doc->id, (string) $visa->id, 'nope']])->assertOk()->json();
        $this->assertSame(2, $zip['files']);
        $this->assertStringStartsWith('http://admin.test/portal-zip/' . $myo->labour_id . '?', $zip['url']);
        $res = $this->get($zip['url'])->assertOk();
        $this->assertSame('application/zip', $res->headers->get('content-type'));
        $this->assertStringStartsWith('PK', $res->streamedContent());
        $this->api($h)->postJson('/api/portal/employer/workers/' . $myo->labour_id . '/zip', ['keys' => ['nope']])->assertStatus(404);
        $this->api($h)->postJson('/api/portal/employer/workers/' . $other->labour_id . '/zip', ['keys' => [(string) $doc->id]])->assertStatus(404);
        $this->get(str_replace('signature=', 'signature=x', $zip['url']))->assertForbidden();

        // document explorer: folders with counts, company totals, file search, multi-folder zip
        $ex = $this->api($h)->getJson('/api/portal/employer/documents')->assertOk()->json();
        $this->assertSame(3, $ex['total']);
        $myoFolder = collect($ex['folders'])->firstWhere('id', $myo->labour_id);
        $this->assertSame(2, $myoFolder['files']);
        $this->assertSame(2, $ex['stats']['files']);
        $types = array_column($ex['stats']['types'], 'name'); sort($types);
        $this->assertSame(['Passport', 'Visa'], $types);
        $this->assertSame([$myo->labour_id], array_column($this->api($h)->getJson('/api/portal/employer/documents?only_files=1')->json('folders'), 'id'));
        $this->assertSame(['ZIN MAR'], array_column($this->api($h)->getJson('/api/portal/employer/documents?q=ZIN')->json('folders'), 'name'));
        $found = $this->api($h)->getJson('/api/portal/employer/documents/search?q=visa')->assertOk()->json();
        $this->assertSame(1, $found['total']);
        $this->assertSame('AA1234567', $found['files'][0]['labour']['passport_number']);
        $this->assertSame(0, $this->api($h)->getJson('/api/portal/employer/documents/search?q=OTHER')->json('total'));
        $sel = $this->api($h)->postJson('/api/portal/employer/documents/zip', ['labours' => [$myo->labour_id, $other->labour_id], 'documents' => [$visa->id]])->assertOk()->json();
        $this->assertSame([1, 1], [$sel['labours'], $sel['documents']]); // the other company's worker was dropped
        $res = $this->get($sel['url'])->assertOk();
        $this->assertSame('application/zip', $res->headers->get('content-type'));
        $this->assertStringStartsWith('PK', $res->streamedContent());
        $this->api($h)->postJson('/api/portal/employer/documents/zip', ['labours' => [$other->labour_id]])->assertStatus(404);

        // every look is logged for the admin page
        $actions = EmployerAccessLog::where('company_user_id', $user->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['login', 'list_workers', 'view_worker', 'download'], array_values(array_unique($actions)));
        $this->assertSame(3, EmployerAccessLog::where('company_user_id', $user->id)->where('action', 'download')->count());
        $this->actingAs($this->admin())->get('/company/1/portal-users')->assertOk()->assertSee('ดาวน์โหลดเอกสาร')->assertSee('Passport – passport.pdf');
    }

    public function test_lockout_disable_reset_and_password_change()
    {
        [$user, $token] = $this->employer();

        // 5 wrong passwords lock the account for 15 minutes
        for ($i = 0; $i < 4; $i++) {
            $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'bad'])->assertStatus(422);
        }
        $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'bad'])->assertStatus(423)->assertJsonPath('message', 'account_locked');
        $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'secret123'])->assertStatus(423);
        Carbon::setTestNow(now()->addMinutes(16));
        $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'secret123'])->assertOk();

        // change own password: wrong current refused, success keeps this token and drops the others
        $h = ['X-Employer-Token' => $token];
        $this->api($h)->patchJson('/api/portal/employer/me/password', ['current_password' => 'nope', 'password' => 'NewPass123'])->assertStatus(422);
        $this->api($h)->patchJson('/api/portal/employer/me/password', ['current_password' => 'secret123', 'password' => 'NewPass123'])->assertOk();
        $this->assertSame(1, EmployerToken::count());
        $this->api($h)->getJson('/api/portal/employer/me')->assertOk();

        // forgot: silent for unknown, mails a reset link for known
        $this->api()->postJson('/api/portal/employer/password/forgot', ['email' => 'nobody@x.test'])->assertOk();
        $this->api()->postJson('/api/portal/employer/password/forgot', ['email' => $user->email])->assertOk();
        Mail::assertSent(EmployerLink::class, fn (EmployerLink $m) => $m->purpose === 'reset' && $m->hasTo($user->email));

        // admin: disable kicks the session out; token expiry; resend for a user with password = reset link
        $this->actingAs($this->admin())->patch('/company/portal-users/' . $user->id, ['name' => 'HR One', 'role' => 'staff', 'status' => 'disable'])->assertRedirect();
        $this->api($h)->getJson('/api/portal/employer/me')->assertStatus(401);
        $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'NewPass123'])->assertStatus(403)->assertJsonPath('message', 'account_disabled');
        $this->actingAs($this->admin())->from('/company/1/portal-users')->post('/company/portal-users/' . $user->id . '/resend')->assertRedirect('/company/1/portal-users');
        $this->assertStringContainsString('ปิดใช้งาน', session('error'));
        $this->actingAs($this->admin())->patch('/company/portal-users/' . $user->id, ['name' => 'HR One', 'role' => 'owner', 'status' => 'enable'])->assertRedirect();
        $this->actingAs($this->admin())->from('/company/1/portal-users')->post('/company/portal-users/' . $user->id . '/resend')->assertRedirect('/company/1/portal-users');
        $this->assertStringContainsString('ลิงก์ตั้งรหัสผ่านใหม่', session('success'));

        $token2 = $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'NewPass123'])->assertOk()->json('token');
        Carbon::setTestNow(now()->addHours(13));
        $this->api(['X-Employer-Token' => $token2])->getJson('/api/portal/employer/me')->assertStatus(401);

        // delete
        $this->actingAs($this->admin())->delete('/company/portal-users/' . $user->id)->assertRedirect();
        $this->assertSame(0, CompanyUser::count());

        // the page needs the permission; Member is sent away
        $this->flushHeaders()->actingAs($this->admin('Member'))->get('/company/1/portal-users')->assertRedirect(route('dashboard'));
    }

    public function test_admin_users_can_enter_the_staff_view_and_pick_any_company()
    {
        $master = User::create(['name' => 'Master One', 'email' => 'master@test.local', 'type' => 'MasterAdmin', 'status' => 'enable', 'password' => bcrypt('MasterPass1')]);
        $member = User::create(['name' => 'Member One', 'email' => 'member@test.local', 'type' => 'Member', 'status' => 'enable', 'password' => bcrypt('MemberPass1')]);

        // a plain Member is refused; a MasterAdmin gets a token with no company yet
        $this->api()->postJson('/api/portal/employer/staff-login', ['email' => 'member@test.local', 'password' => 'MemberPass1'])->assertStatus(403)->assertJsonPath('message', 'not_allowed');
        $this->api()->postJson('/api/portal/employer/staff-login', ['email' => 'master@test.local', 'password' => 'nope'])->assertStatus(422);
        $res = $this->api()->postJson('/api/portal/employer/staff-login', ['email' => 'master@test.local', 'password' => 'MasterPass1'])->assertOk();
        $res->assertJsonPath('user.is_staff', true)->assertJsonPath('user.name', 'Master One')->assertJsonPath('company', null);
        $token = $res->json('token');
        $h = ['X-Employer-Token' => $token];
        $this->assertNull(EmployerToken::first()->company_user_id);
        $this->assertSame($master->id, (int) EmployerToken::first()->user_id);

        // data routes wait for a company; the company list is searchable
        $this->api($h)->getJson('/api/portal/employer/dashboard')->assertStatus(409)->assertJsonPath('message', 'company_not_selected');
        $this->api($h)->getJson('/api/portal/employer/workers')->assertStatus(409);
        $list = $this->api($h)->getJson('/api/portal/employer/companies')->assertOk()->json('companies');
        $this->assertSame(['บริษัท บี จำกัด', 'แสงลินฟู้ดส์'], array_column($list, 'name'));
        $this->assertSame(2, collect($list)->firstWhere('id', 1)['working']);
        $this->assertSame(['แสงลินฟู้ดส์'], array_column($this->api($h)->getJson('/api/portal/employer/companies?q=' . urlencode('แสง'))->json('companies'), 'name'));

        // pick company 1, then everything is scoped to it; switch to company 2
        $this->api($h)->postJson('/api/portal/employer/company', ['company_id' => 999])->assertStatus(404);
        $this->api($h)->postJson('/api/portal/employer/company', ['company_id' => 1])->assertOk()->assertJsonPath('company.name', 'แสงลินฟู้ดส์');
        $this->api($h)->getJson('/api/portal/employer/me')->assertOk()->assertJsonPath('company.id', 1)->assertJsonPath('user.is_staff', true);
        $this->assertSame(2, $this->api($h)->getJson('/api/portal/employer/dashboard')->assertOk()->json('summary.job'));
        $this->assertSame(['MYO MIN AUNG', 'ZIN MAR'], array_column($this->api($h)->getJson('/api/portal/employer/workers')->json('workers'), 'name'));
        $this->api($h)->postJson('/api/portal/employer/company', ['company_id' => 2])->assertOk()->assertJsonPath('company.name', 'บริษัท บี จำกัด');
        $this->assertSame(['OTHER CO'], array_column($this->api($h)->getJson('/api/portal/employer/workers')->json('workers'), 'name'));
        $other = LabourModel::where('labour_passport_number', 'BB0000001')->firstOrFail();
        $this->api($h)->getJson('/api/portal/employer/workers/' . $other->labour_id)->assertOk();

        // staff cannot change a password here; employer accounts cannot use the staff routes
        $this->api($h)->patchJson('/api/portal/employer/me/password', ['current_password' => 'x', 'password' => 'NewPass123'])->assertStatus(403);
        [$emp, $empToken] = $this->employer();
        $this->api(['X-Employer-Token' => $empToken])->getJson('/api/portal/employer/companies')->assertStatus(403);
        $this->api(['X-Employer-Token' => $empToken])->postJson('/api/portal/employer/company', ['company_id' => 2])->assertStatus(403);

        // the trail names the admin, flagged as staff, on the admin page of that company
        $rows = EmployerAccessLog::where('user_id', $master->id)->orderBy('id')->get();
        $this->assertSame(['select_company', 'list_workers', 'select_company', 'list_workers', 'view_worker'], $rows->pluck('action')->all());
        $this->assertTrue($rows->every(fn ($r) => $r->company_user_id === null));
        $this->flushHeaders()->actingAs($this->admin())->get('/company/2/portal-users')->assertOk()->assertSee('Master One')->assertSee('เจ้าหน้าที่');

        // a disabled admin loses the staff token at once; a Member with company.portal_view is allowed in
        $master->status = 'disable';
        $master->save();
        $this->api($h)->getJson('/api/portal/employer/me')->assertStatus(401);
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_06_000001_create_roles_tables.php', '--force' => true]);
        DB::table('role_permissions')->insert(['role_key' => 'Member', 'permission' => 'company.portal_view']);
        Permissions::forget();
        $this->api()->postJson('/api/portal/employer/staff-login', ['email' => 'member@test.local', 'password' => 'MemberPass1'])->assertOk()->assertJsonPath('user.is_staff', true);
    }

    public function test_two_step_login_with_an_e_mailed_code()
    {
        [$user, $token] = $this->employer();
        $h = ['X-Employer-Token' => $token];

        // switch on (needs the password); the next login answers with a challenge, not a token
        $this->api($h)->patchJson('/api/portal/employer/me/two-factor', ['enabled' => true, 'current_password' => 'wrong'])->assertStatus(422);
        $this->api($h)->patchJson('/api/portal/employer/me/two-factor', ['enabled' => true, 'current_password' => 'secret123'])->assertOk()->assertJsonPath('user.two_factor', true);
        $res = $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'secret123'])->assertOk();
        $res->assertJsonPath('two_factor', true)->assertJsonMissing(['token'])->assertJsonPath('email_hint', 'hr*@saenglin.test');
        $challenge = $res->json('challenge');
        $code = null;
        Mail::assertSent(EmployerOtp::class, function (EmployerOtp $m) use (&$code, $user) { $code = $m->code; return $m->hasTo($user->email); });
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // wrong code, resend too soon, then the right code -> token; the challenge is single-use
        $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422)->assertJsonPath('message', 'otp_invalid');
        $this->api()->postJson('/api/portal/employer/login/resend', ['challenge' => $challenge])->assertOk()->assertJsonPath('ok', false);
        $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => 'nope', 'code' => $code])->assertStatus(410);
        $ok = $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => $code])->assertOk();
        $this->assertNotEmpty($ok->json('token'));
        $this->api(['X-Employer-Token' => $ok->json('token')])->getJson('/api/portal/employer/me')->assertOk()->assertJsonPath('user.two_factor', true);
        $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => $code])->assertStatus(410);

        // 5 wrong guesses burn the challenge; an expired challenge is gone too
        $challenge = $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'secret123'])->json('challenge');
        for ($i = 0; $i < 4; $i++) {
            $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => '111111'])->assertStatus(422);
        }
        $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => '111111'])->assertStatus(410);
        $challenge = $this->api()->postJson('/api/portal/employer/login', ['email' => $user->email, 'password' => 'secret123'])->json('challenge');
        Carbon::setTestNow(now()->addMinutes(11));
        $this->api()->postJson('/api/portal/employer/login/verify', ['challenge' => $challenge, 'code' => '123456'])->assertStatus(410);
        Carbon::setTestNow(now()->subMinutes(11));

        // the admin forces it: the employer can no longer switch it off; the admin page shows the OTP badge
        $this->actingAs($this->admin())->patch('/company/portal-users/' . $user->id, ['name' => 'HR One', 'role' => 'staff', 'status' => 'enable', 'two_factor_required' => 1])->assertRedirect();
        $this->api($h)->patchJson('/api/portal/employer/me/two-factor', ['enabled' => false, 'current_password' => 'secret123'])->assertStatus(422)->assertJsonPath('message', 'two_factor_required');
        $this->flushHeaders()->actingAs($this->admin())->get('/company/1/portal-users')->assertOk()->assertSee('>OTP<', false);

        // profile: name can be changed, e-mail cannot
        $this->api($h)->patchJson('/api/portal/employer/me', ['name' => 'HR Renamed'])->assertOk()->assertJsonPath('user.name', 'HR Renamed');
        $this->assertSame('HR Renamed', $user->fresh()->name);
    }

    public function test_reports_are_built_from_a_spec_for_the_employers_company_only_and_served_through_signed_links()
    {
        [$user, $token] = $this->employer();
        $h = ['X-Employer-Token' => $token];

        // catalogue: presets, filter options (nationalities of this company only), columns
        $cat = $this->api($h)->getJson('/api/portal/employer/reports')->assertOk()->json();
        $this->assertSame(['workers', 'expiring', 'expired', 'ninety', 'resigned', 'monthly'], array_column($cat['presets'], 'key'));
        $this->assertSame(['myanmar', 'lao'], array_column($cat['filters']['nationalities'], 'code'));
        $this->assertContains('tenure', array_column($cat['columns'], 'key'));
        $this->assertNotContains('note', array_column($cat['columns'], 'key'));

        // live count follows the filters
        $this->assertSame(3, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => []])->assertOk()->json('rows'));
        $this->assertSame(2, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['status' => ['job']]])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['status' => ['job'], 'nationality' => ['lao']]])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['sex' => 'female']])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['date_field' => 'visa_end', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31']])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['expiring' => ['doc' => 'visa', 'within' => 30]]])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['expired' => ['doc' => 'all']]])->json('rows'));
        $this->assertSame(1, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['keyword' => 'ZIN']])->json('rows'));
        $this->assertSame(0, $this->api($h)->postJson('/api/portal/employer/reports/count', ['filters' => ['keyword' => 'OTHER']])->json('rows'));

        // Excel with chosen columns + sort; nothing from company 2; signed link downloads once valid
        $spec = ['format' => 'xlsx', 'title' => 'ทดสอบ', 'filters' => ['status' => ['job', 'resign']], 'columns' => ['fullname', 'tenure', 'docs_due', 'visa_date_end'], 'sort' => 'visa_end', 'dir' => 'desc'];
        $r = $this->api($h)->postJson('/api/portal/employer/reports', $spec)->assertOk()->json();
        $this->assertSame(3, $r['rows']);
        $this->assertStringContainsString('แสงลินฟู้ดส์ – ทดสอบ', $r['title']);
        $this->assertStringStartsWith('http://admin.test/portal-report/custom_', $r['url']);
        $dl = $this->get($r['url'])->assertOk();
        $this->assertStringContainsString('attachment', (string) $dl->headers->get('content-disposition'));
        $this->get(str_replace('signature=', 'signature=x', $r['url']))->assertForbidden();

        // PDF from the "expiring" preset spec, and the monthly summary
        $preset = collect($cat['presets'])->firstWhere('key', 'expiring')['spec'];
        $r = $this->api($h)->postJson('/api/portal/employer/reports', $preset + ['format' => 'pdf', 'preset' => 'expiring'])->assertOk()->json();
        $this->assertSame(1, $r['rows']);
        $file = basename(parse_url($r['url'], PHP_URL_PATH));
        $this->assertStringStartsWith('expiring_', $file);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get('employer-reports/' . $file));
        $this->assertSame(13, $this->api($h)->postJson('/api/portal/employer/reports', ['type' => 'monthly', 'format' => 'xlsx'])->assertOk()->json('rows'));
        $this->api($h)->postJson('/api/portal/employer/reports', ['format' => 'docx'])->assertStatus(422);

        // every report is in the trail
        $this->assertSame(3, EmployerAccessLog::where('company_user_id', $user->id)->where('action', 'report')->count());
    }

    public function test_employers_raise_tickets_that_staff_answer_in_the_admin()
    {
        config(['services.tickets.notify' => 'ops@importer.test, boss@importer.test']);
        $this->assertTrue(Permissions::has('Admin', 'tickets.reply'));
        $this->assertTrue(Permissions::has('Member', 'tickets.view'));
        $this->assertFalse(Permissions::has('Member', 'tickets.reply'));
        $staff = User::create(['name' => 'Staff One', 'email' => 'staff@importer.test', 'password' => bcrypt('x'), 'type' => 'Admin', 'status' => 'enable']);
        [$user, $token] = $this->employer();
        $h = ['X-Employer-Token' => $token];
        $myo = LabourModel::where('labour_passport_number', 'AA1234567')->firstOrFail();
        $other = LabourModel::where('labour_passport_number', 'BB0000001')->firstOrFail();

        // form data: only the employer's own workers
        $meta = $this->api($h)->getJson('/api/portal/employer/tickets/meta')->assertOk()->json();
        $this->assertSame(['MYO MIN AUNG', 'ZIN MAR', 'OLD GUY'], array_column($meta['workers'], 'full_name'));
        $this->assertSame('data_fix', $meta['categories'][0]['key']);

        // open a ticket with an attachment; a worker of another company is refused; validation
        $this->api($h)->post('/api/portal/employer/tickets', ['category' => 'data_fix', 'subject' => 'x', 'body' => 'y', 'labour_id' => $other->labour_id])->assertStatus(422)->assertJsonPath('message', 'worker_not_found');
        $this->api($h)->post('/api/portal/employer/tickets', ['category' => 'data_fix', 'subject' => 'x', 'body' => 'y', 'labour_ids' => [$myo->labour_id, $other->labour_id]])->assertStatus(422)->assertJsonPath('message', 'worker_not_found'); // one foreign id spoils the set
        $this->api($h)->post('/api/portal/employer/tickets', ['category' => 'bogus', 'subject' => 'x', 'body' => 'y'])->assertStatus(422);
        $res = $this->api($h)->post('/api/portal/employer/tickets', [
            'category' => 'data_fix', 'priority' => 'high', 'subject' => 'วันเกิดผิด', 'body' => "วันเกิดในระบบ 06/12/1997\nที่ถูกคือ 06/12/1996", 'labour_ids' => [$myo->labour_id, LabourModel::where('labour_passport_number', 'AA2222222')->value('labour_id')],
            'files' => [UploadedFile::fake()->create('passport.pdf', 120, 'application/pdf')],
        ])->assertStatus(201);
        $ticket = EmployerTicket::findOrFail($res->json('id'));
        $this->assertSame('T2611-000' . $ticket->id, $ticket->number);
        $this->assertSame(['open', 'high', 1, (int) $myo->labour_id, true, false], [$ticket->status, $ticket->priority, (int) $ticket->company_user_id, (int) $ticket->labour_id, $ticket->staff_unread, $ticket->employer_unread]);
        $this->assertSame(1, $ticket->files()->count());
        $this->assertSame(['MYO MIN AUNG', 'ZIN MAR'], array_column($ticket->labourList(), 'full_name'));
        Storage::disk('r2')->assertExists($ticket->files()->first()->path); // attachments go to R2, never the host
        $this->assertSame('r2', $ticket->files()->first()->disk);
        Storage::disk('local')->assertMissing($ticket->files()->first()->path);
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->hasTo('ops@importer.test') && $m->hasTo('boss@importer.test') && ! $m->toEmployer && str_contains($m->url, '/tickets/' . $ticket->id));
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->hasTo('hr@saenglin.test') && $m->toEmployer && $m->event === 'รับเรื่องของคุณแล้ว'); // confirmation to the employer
        $this->assertSame('ticket', EmployerAccessLog::latest('id')->first()->action);

        // the employer's list and detail (own company only)
        $list = $this->api($h)->getJson('/api/portal/employer/tickets')->assertOk()->json();
        $this->assertSame([1, 1, 1], [$list['total'], $list['counts']['active'], $list['counts']['open']]);
        $this->assertSame('รอเจ้าหน้าที่', $list['tickets'][0]['status_label']);
        $this->assertSame(['MYO MIN AUNG', 'ZIN MAR'], array_column($list['tickets'][0]['labours'], 'full_name'));
        $detail = $this->api($h)->getJson('/api/portal/employer/tickets/' . $ticket->id)->assertOk()->json('ticket');
        $this->assertCount(1, $detail['messages']);
        $this->assertSame('passport.pdf', $detail['messages'][0]['files'][0]['name']);
        $this->get($detail['messages'][0]['files'][0]['url'])->assertOk(); // signed link, no login
        $this->get('/portal-ticket-file/' . $ticket->files()->first()->id)->assertStatus(403); // unsigned
        [$u2, $t2] = $this->employer('hr@other.test', 2);
        $this->api(['X-Employer-Token' => $t2])->getJson('/api/portal/employer/tickets/' . $ticket->id)->assertStatus(404);
        $this->assertSame(0, $this->api(['X-Employer-Token' => $t2])->getJson('/api/portal/employer/tickets')->json('total'));

        // admin UI: list with badge, detail, reply with status change -> employer mailed, internal note hidden from the employer
        $this->actingAs($this->admin())->get('/tickets')->assertOk()->assertSee('วันเกิดผิด')->assertSee('แสงลินฟู้ดส์')->assertSee('เรื่องแจ้งจากนายจ้าง')->assertSee('ข้อความใหม่ 1 เรื่อง'); // sidebar + topbar badge
        $this->actingAs($this->admin())->get('/tickets/' . $ticket->id)->assertOk()->assertSee('06/12/1996')->assertSee('passport.pdf')->assertSee('MYO MIN AUNG')->assertSee('ZIN MAR')->assertSee('แรงงาน (2)');
        $this->actingAs($this->admin())->get('/tickets?q=ZIN')->assertOk()->assertSee('วันเกิดผิด')->assertSee('+1');
        $this->assertFalse($ticket->fresh()->staff_unread);
        $this->actingAs($staff)->post('/tickets/' . $ticket->id . '/reply', ['body' => 'รับเรื่องแล้ว กำลังตรวจสอบกับเอกสารครับ'])->assertRedirect('/tickets/' . $ticket->id);
        $ticket->refresh();
        $this->assertSame(['in_progress', 'staff', true, (int) $staff->id], [$ticket->status, $ticket->last_reply_by, $ticket->employer_unread, (int) $ticket->assigned_to]);
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->hasTo('hr@saenglin.test') && $m->toEmployer && $m->url === 'https://employer.test/tickets/' . $ticket->id);
        $this->actingAs($staff)->post('/tickets/' . $ticket->id . '/reply', ['body' => 'โน้ต: เช็คกับ HR ของเราก่อน', 'internal' => 1])->assertRedirect();
        $this->actingAs($this->admin())->get('/tickets/file/' . $ticket->files()->first()->id)->assertOk();
        $this->actingAs($this->admin('Member'))->post('/tickets/' . $ticket->id . '/reply', ['body' => 'nope'])->assertStatus(403);

        $detail = $this->api($h)->getJson('/api/portal/employer/tickets/' . $ticket->id)->assertOk()->json('ticket');
        $this->assertSame(['employer', 'staff', 'staff'], array_column($detail['messages'], 'from'));
        $this->assertSame(['message', 'message', 'status'], array_column($detail['messages'], 'kind')); // the status change is shown, the internal note is not
        $this->assertStringNotContainsString('โน้ต', json_encode($detail, JSON_UNESCAPED_UNICODE));
        $this->assertSame('กำลังดำเนินการ', $detail['status_label']);
        $this->assertFalse($ticket->fresh()->employer_unread); // reading marks it read
        $this->assertSame(0, $this->api($h)->getJson('/api/portal/employer/tickets/unread')->assertOk()->json('count'));
        $this->actingAs($staff)->post('/tickets/' . $ticket->id . '/reply', ['body' => 'แก้ไขให้แล้วครับ'])->assertRedirect();
        $this->assertSame(1, $this->api($h)->getJson('/api/portal/employer/tickets/unread')->json('count'));

        // employer replies -> staff unread; staff resolve; employer reply reopens; employer closes; closed = no more replies
        $this->api($h)->post('/api/portal/employer/tickets/' . $ticket->id . '/reply', ['body' => 'แนบสำเนาเพิ่มครับ', 'files' => [UploadedFile::fake()->image('id.jpg')]])->assertOk();
        $this->assertTrue($ticket->fresh()->staff_unread);
        $this->actingAs($staff)->patch('/tickets/' . $ticket->id, ['status' => 'resolved', 'assigned_to' => $staff->id, 'priority' => 'normal', 'staff_unread' => 0])->assertRedirect();
        $this->assertSame(['resolved', 'normal'], [$ticket->fresh()->status, $ticket->fresh()->priority]);
        $this->assertNotNull($ticket->fresh()->resolved_at);
        $this->api($h)->post('/api/portal/employer/tickets/' . $ticket->id . '/reply', ['body' => 'ยังไม่ตรงครับ'])->assertOk()->assertJsonPath('status', 'open');
        $this->api($h)->post('/api/portal/employer/tickets/' . $ticket->id . '/close')->assertOk()->assertJsonPath('status', 'closed');
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->toEmployer && $m->event === 'ปิดเรื่องแล้ว');
        $this->api($h)->post('/api/portal/employer/tickets/' . $ticket->id . '/reply', ['body' => 'late'])->assertStatus(409)->assertJsonPath('message', 'ticket_closed');
        $this->assertSame(0, $this->api($h)->getJson('/api/portal/employer/tickets')->json('counts.active'));

        // delete needs tickets.delete (MasterAdmin); files go with it
        $path = $ticket->files()->first()->path;
        $this->actingAs($staff)->delete('/tickets/' . $ticket->id)->assertStatus(403);
        $this->actingAs($this->admin())->delete('/tickets/' . $ticket->id)->assertRedirect('/tickets');
        $this->assertSame(0, EmployerTicket::count());
        Storage::disk('r2')->assertMissing($path);
    }

    public function test_tickets_waiting_for_the_employer_close_by_themselves_after_24_hours()
    {
        $staff = User::create(['name' => 'Staff One', 'email' => 'staff@importer.test', 'password' => bcrypt('x'), 'type' => 'Admin', 'status' => 'enable']);
        [$user, $token] = $this->employer();
        $h = ['X-Employer-Token' => $token];
        $mk = function (string $subject) use (&$h) {
            return EmployerTicket::findOrFail($this->api($h)->post('/api/portal/employer/tickets', ['category' => 'other', 'subject' => $subject, 'body' => 'x'])->json('id'));
        };
        $waiting = $mk('รอนายจ้าง');
        $resolved = $mk('แก้แล้ว');
        $open = $mk('ยังเปิด');
        $this->actingAs($staff)->post('/tickets/' . $waiting->id . '/reply', ['body' => 'ขอข้อมูลเพิ่ม', 'status' => 'waiting'])->assertRedirect();
        $this->actingAs($staff)->post('/tickets/' . $resolved->id . '/reply', ['body' => 'แก้ให้แล้ว', 'status' => 'resolved'])->assertRedirect();
        $this->actingAs($staff)->post('/tickets/' . $open->id . '/reply', ['body' => 'รับเรื่อง'])->assertRedirect(); // in_progress: never auto-closed
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->toEmployer && $m->ticket->id === $waiting->id && $m->event === 'เจ้าหน้าที่ตอบกลับ');

        // 23 h later nothing happens; after 24 h the two waiting tickets close, the employer is mailed, the open one stays
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->artisan('tickets:auto-close')->expectsOutput('Closed 0 ticket(s) without an employer reply for 24 h.');
        Carbon::setTestNow('2026-12-01 10:30:00');
        $this->artisan('tickets:auto-close')->expectsOutput('Closed 2 ticket(s) without an employer reply for 24 h.');
        $this->assertSame(['closed', 'closed', 'in_progress'], [$waiting->fresh()->status, $resolved->fresh()->status, $open->fresh()->status]);
        $this->assertTrue($waiting->fresh()->employer_unread);
        $last = \App\Models\company\EmployerTicketMessage::where('ticket_id', $waiting->id)->orderByDesc('id')->first();
        $this->assertStringContainsString('ปิดเรื่องอัตโนมัติ', $last->body);
        $this->assertSame(['status', 'ระบบ'], [$last->kind, $last->authorName()]);
        Mail::assertSent(EmployerTicketMail::class, fn (EmployerTicketMail $m) => $m->toEmployer && $m->ticket->id === $waiting->id && str_starts_with($m->event, 'ปิดเรื่องอัตโนมัติ'));
        $h = ['X-Employer-Token' => $this->api()->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'secret123'])->json('token')]; // the 12 h session expired with the clock
        $this->assertSame('ปิดเรื่องแล้ว', $this->api($h)->getJson('/api/portal/employer/tickets/' . $waiting->id)->assertOk()->json('ticket.status_label'));

        // an employer reply before the deadline keeps the ticket alive (it reopens), and the inline safety net runs at most once per 10 min
        $late = $mk('ตอบทัน');
        $this->actingAs($staff)->post('/tickets/' . $late->id . '/reply', ['body' => 'ขอข้อมูล', 'status' => 'waiting'])->assertRedirect();
        Carbon::setTestNow('2026-12-02 09:00:00');
        $h = ['X-Employer-Token' => $this->api()->postJson('/api/portal/employer/login', ['email' => 'hr@saenglin.test', 'password' => 'secret123'])->json('token')];
        $this->api($h)->post('/api/portal/employer/tickets/' . $late->id . '/reply', ['body' => 'นี่ครับ'])->assertOk()->assertJsonPath('status', 'open');
        Carbon::setTestNow('2026-12-02 20:00:00');
        $this->api($h)->getJson('/api/portal/employer/tickets')->assertOk(); // inline auto-close: nothing qualifies (status open)
        $this->assertSame('open', $late->fresh()->status);
        config(['services.tickets.auto_close_hours' => 0]);
        $this->artisan('tickets:auto-close')->expectsOutput('Auto-close is off (TICKET_AUTO_CLOSE_HOURS=0).');
    }

    public function test_without_mail_the_admin_gets_the_link_to_pass_on()
    {
        config(['mail.default' => 'log']);
        $res = $this->actingAs($this->admin())->post('/company/1/portal-users', ['name' => 'No Mail', 'email' => 'nomail@x.test', 'role' => 'staff']);
        $res->assertRedirect(route('company.users.index', 1));
        $this->assertStringStartsWith('https://employer.test/password/set/', session('employer_link'));
        Mail::assertNothingSent();
        $this->actingAs($this->admin())->get('/company/1/portal-users')->assertOk()->assertSee('ยังไม่ได้ตั้งค่าส่งอีเมล');
    }
}
