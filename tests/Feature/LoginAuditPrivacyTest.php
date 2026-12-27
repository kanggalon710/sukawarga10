<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** People type their PIN into the username field: the audit log must not keep it. */
class LoginAuditPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_username_is_not_written_to_the_audit_log(): void
    {
        foreach (['739154', '3205999999990001', 'uji 4821'] as $typed) {
            $this->post('/login', ['username' => $typed, 'pin' => '000000'])->assertRedirect();
        }
        // Fourth attempt takes the rate limited branch.
        $this->post('/login', ['username' => '739154', 'pin' => '000000'])->assertRedirect();

        $this->assertSame(3, AuditLog::withoutGlobalScopes()->where('aksi', 'login_failed')->count());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('aksi', 'login_blocked')->count());
        $stored = AuditLog::withoutGlobalScopes()->get()->toJson();
        foreach (['739154', '3205999999990001', '4821'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        // Still useful for spotting an attack.
        $this->assertStringContainsString('127.0.0.1', $stored);
    }

    public function test_wrong_pin_names_the_existing_account_but_never_the_typed_pin(): void
    {
        User::create([
            'user_id' => 'u_audit', 'username' => 'ujiaudit', 'namaLengkap' => 'Akun Uji',
            'pin' => Hash::make('654321'), 'level' => 'warga', 'status' => 'aktif',
        ]);

        $this->post('/login', ['username' => 'ujiaudit', 'pin' => '739154'])->assertRedirect();

        $log = AuditLog::withoutGlobalScopes()->where('aksi', 'login_failed')->sole();
        $this->assertStringContainsString('ujiaudit', $log->deskripsi);
        $this->assertStringNotContainsString('739154', $log->toJson());
    }
}
