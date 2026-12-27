<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Legacy accounts may still hold a plaintext PIN. The migration hashes them so
 * the plaintext comparison at login can go, without locking any resident out.
 */
class HashPlaintextPinTest extends TestCase
{
    use RefreshDatabase;

    /** username => PIN stored as plaintext by the legacy app (invented values). */
    private const PLAINTEXT = [
        'uji_empat' => '4821',
        'uji_enam' => '739154',
        'uji_nol' => '001234',
        'uji_semua_nol' => '0000',
        'uji_panjang' => 'pinlama-88',
    ];

    private function account(string $username, string $storedPin): int
    {
        // Query builder on purpose: writes the raw legacy value, no model hooks.
        return DB::table('users')->insertGetId([
            'user_id' => 'u_'.$username, 'username' => $username, 'namaLengkap' => 'Akun Uji',
            'pin' => $storedPin, 'level' => 'warga', 'status' => 'aktif',
        ]);
    }

    private function storedPin(string $username): string
    {
        return DB::table('users')->where('username', $username)->value('pin');
    }

    private function migrate(): string
    {
        $migration = require database_path('migrations/2026_12_27_000001_hash_plaintext_pins.php');
        ob_start();
        $migration->up();

        return ob_get_clean();
    }

    private function assertLogin(string $username, string $pin, bool $succeeds): void
    {
        RateLimiter::clear('login|127.0.0.1');
        $this->post('/login', ['username' => $username, 'pin' => $pin])->assertRedirect();
        $succeeds ? $this->assertAuthenticated() : $this->assertGuest();
        auth()->logout();
        $this->flushSession();
    }

    public function test_every_plaintext_owner_can_log_in_with_the_same_pin_after_migration(): void
    {
        foreach (self::PLAINTEXT as $username => $pin) {
            $this->account($username, $pin);
        }

        $this->migrate();

        foreach (self::PLAINTEXT as $username => $pin) {
            $this->assertTrue(Hash::isHashed($this->storedPin($username)), $username);
            $this->assertLogin($username, $pin, true);
            $this->assertLogin($username, '999999', false);
        }
        // Leading zeros are significant: "1234" must not open "001234".
        $this->assertLogin('uji_nol', '1234', false);
    }

    public function test_hashed_pins_are_untouched_and_still_work(): void
    {
        // Cost 4 differs from the configured cost: must not be rehashed either.
        $hash = Hash::make('654321', ['rounds' => 4]);
        $this->account('uji_hash', $hash);

        $this->migrate();

        $this->assertSame($hash, $this->storedPin('uji_hash'));
        $this->assertLogin('uji_hash', '654321', true);
    }

    public function test_bcrypt_hash_from_another_library_becomes_usable(): void
    {
        $hash = Hash::make('654321', ['rounds' => 4]);
        foreach (['a', 'b'] as $label) {
            $this->account('uji_2'.$label, '$2'.$label.'$'.substr($hash, 4));
        }

        $this->migrate();

        $this->assertLogin('uji_2a', '654321', true);
        $this->assertLogin('uji_2b', '654321', true);
        $this->assertLogin('uji_2b', '654320', false);
    }

    public function test_empty_pin_stays_empty_and_never_grants_access(): void
    {
        $this->account('uji_kosong', '');

        $output = $this->migrate();

        $this->assertSame('', $this->storedPin('uji_kosong'));
        $this->assertStringContainsString('kosong: 1', $output);
        $this->post('/login', ['username' => 'uji_kosong', 'pin' => ''])->assertSessionHasErrors('pin');
        $this->assertGuest();
        $this->assertLogin('uji_kosong', '0', false);
        $this->assertLogin('uji_kosong', '000000', false);
    }

    public function test_migration_is_repeatable_and_does_not_print_pins_or_usernames(): void
    {
        foreach (self::PLAINTEXT as $username => $pin) {
            $this->account($username, $pin);
        }

        $output = $this->migrate();
        $afterFirst = DB::table('users')->orderBy('id')->pluck('pin', 'username')->all();
        $output .= $this->migrate();

        $this->assertSame($afterFirst, DB::table('users')->orderBy('id')->pluck('pin', 'username')->all());
        foreach (self::PLAINTEXT as $username => $pin) {
            $this->assertStringNotContainsString($pin, $output);
            $this->assertStringNotContainsString($username, $output);
        }
    }

    public function test_unknown_hash_format_is_reported_not_rewritten(): void
    {
        $this->account('uji_asing', '$legacy$abcdef');

        $output = $this->migrate();

        $this->assertSame('$legacy$abcdef', $this->storedPin('uji_asing'));
        $this->assertStringContainsString('format tidak dikenal: 1', $output);
    }

    public function test_stored_spaces_do_not_lock_an_owner_out(): void
    {
        $this->account('uji_spasi', " 4821 \n");
        $this->account('uji_hash_spasi', ' '.Hash::make('739154'));
        $this->account('uji_kosong_spasi', '  ');

        $this->migrate();

        $this->assertLogin('uji_spasi', '4821', true);
        $this->assertLogin('uji_hash_spasi', '739154', true);
        $this->assertSame('  ', $this->storedPin('uji_kosong_spasi'));
    }

    public function test_an_md5_value_is_not_mistaken_for_a_pin(): void
    {
        $this->account('uji_md5', md5('4821'));

        $this->assertStringContainsString('format tidak dikenal: 1', $this->migrate());
        $this->assertSame(md5('4821'), $this->storedPin('uji_md5'));
    }

    public function test_login_no_longer_accepts_a_plaintext_row(): void
    {
        $this->account('uji_polos', '4821');

        $this->assertLogin('uji_polos', '4821', false);
        $this->assertSame('4821', $this->storedPin('uji_polos'), 'login must not migrate rows itself');
    }
}
