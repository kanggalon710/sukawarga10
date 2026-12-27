<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Keluarga;
use App\Models\User;
use App\Services\MpwaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Broadcasts may only go out from a configured sender: the number saved by the
 * tenant or one listed in services.mpwa.senders. All numbers here are invented.
 */
class MpwaSenderTest extends TestCase
{
    use RefreshDatabase;

    private const SAVED = '6280000000001';

    private const FROM_CONFIG = '6280000000002';

    private const FOREIGN = '6280000000099';

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['status' => true])]);
        config(['services.mpwa.senders' => [self::FROM_CONFIG]]);

        AppSetting::simpanRahasia('mpwa_api_key', 'kunci-uji');
        AppSetting::simpan('mpwa_sender', self::SAVED);

        $this->secretary = $this->pasangPeranSetaraLevel(User::create([
            'user_id' => 'u_kirim', 'username' => 'ujikirim', 'namaLengkap' => 'Sekretaris Uji',
            'pin' => Hash::make('123456'), 'level' => 'sekretaris', 'status' => 'aktif',
        ]));
        Keluarga::create([
            'keluarga_id' => 'kk_kirim', 'nama' => 'Keluarga Uji', 'alamat' => 'Jl. Uji',
            'rt' => '01', 'status' => 'aktif', 'noHP' => '6280000001111',
        ]);
    }

    private function broadcast(mixed $sender)
    {
        return $this->actingAs($this->secretary)->postJson('/mpwa/broadcast', [
            'pesan' => 'Uji', 'target' => 'semua', 'sender' => $sender,
        ]);
    }

    public function test_foreign_sender_is_rejected_before_anything_is_sent(): void
    {
        $this->broadcast(self::FOREIGN)->assertStatus(422)->assertJson(['success' => false]);
        $this->broadcast(['x'])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_configured_senders_work_in_any_notation(): void
    {
        foreach ([self::SAVED, self::FROM_CONFIG, '080000000002'] as $sender) {
            $this->broadcast($sender)->assertOk()->assertJson(['success' => true, 'sent' => 1]);
        }

        Http::assertSentCount(3);
        Http::assertSent(fn (HttpRequest $r) => $r['sender'] === self::SAVED);
        Http::assertNotSent(fn (HttpRequest $r) => ! in_array($r['sender'], [self::SAVED, self::FROM_CONFIG], true));
    }

    public function test_connection_test_with_the_stored_key_needs_a_configured_sender(): void
    {
        $data = ['test_number' => '6280000001111', 'sender' => self::FOREIGN];

        $this->actingAs($this->secretary)->postJson('/mpwa/test', $data)
            ->assertStatus(422)->assertJson(['success' => false]);
        Http::assertNothingSent();

        // Trying a new key and number together before saving them stays possible.
        $this->actingAs($this->secretary)->postJson('/mpwa/test', $data + ['api_key' => 'kunci-baru'])
            ->assertOk()->assertJson(['success' => true]);
        Http::assertSent(fn (HttpRequest $r) => $r['api_key'] === 'kunci-baru');
    }

    public function test_no_key_value_lets_a_foreign_sender_use_the_stored_key(): void
    {
        $data = ['test_number' => '6280000001111', 'sender' => self::FOREIGN];

        foreach (['0', '', '  ', [], ['x'], null, false, (string) MpwaService::apiKey()] as $key) {
            $this->actingAs($this->secretary)->postJson('/mpwa/test', $data + ['api_key' => $key]);
        }

        Http::assertNotSent(fn (HttpRequest $r) => $r['api_key'] === MpwaService::apiKey());
        $this->actingAs($this->secretary)->postJson('/mpwa/test', ['sender' => [self::FOREIGN]] + $data)->assertStatus(422);
    }

    public function test_page_offers_exactly_the_configured_senders(): void
    {
        $senders = $this->actingAs($this->secretary)->get('/mpwa')->assertOk()->viewData('senders');

        $this->assertSame([self::SAVED, self::FROM_CONFIG], array_map('strval', array_keys($senders)));
    }

    public function test_default_config_keeps_the_previously_hardcoded_numbers(): void
    {
        $config = require config_path('services.php');

        $this->assertCount(4, $config['mpwa']['senders']);
        foreach ($config['mpwa']['senders'] as $number) {
            $this->assertSame($number, normalizeWa($number));
        }
    }
}
