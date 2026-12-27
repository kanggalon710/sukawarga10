<?php

namespace Tests\Feature;

use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The add-family form gives all input back after a rejection, and a rejected
 * form saves nothing. The browser fills the fields from the JSON checked here.
 */
class AddFamilyFormRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const NIK = '9999010101900001';

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake('local');
        $this->secretary = $this->pasangPeranSetaraLevel(User::create([
            'user_id' => 'u_form', 'username' => 'ujiform', 'namaLengkap' => 'Sekretaris Uji',
            'pin' => Hash::make('123456'), 'level' => 'sekretaris', 'status' => 'aktif',
        ]));
    }

    private function form(array $changes = []): array
    {
        return array_merge([
            'nama' => 'Keluarga </script> Uji', 'rt' => '02', 'alamat' => 'Jl. Uji No. 1', 'jumlahAnggota' => '3',
            'statusRumah' => 'Milik Sendiri', 'aset_motor' => '1', 'penyakitKronis' => ['Asma'], 'ikutPadaringan' => '1',
            'anggota_nama' => ['Anggota Satu', 'Anggota Dua'], 'anggota_jk' => ['P', 'L'],
            'anggota_status' => ['Istri', 'Anak'], 'anggota_nik' => ['', ''],
        ], $changes);
    }

    private function submit(array $data)
    {
        return $this->actingAs($this->secretary)->from('/warga/create')->post('/warga', $data);
    }

    private function restored(): ?array
    {
        $html = $this->get('/warga/create')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/const isianLama = (.*);$/m', $html, $m));

        return json_decode($m[1], true);
    }

    public function test_all_input_comes_back_after_a_validation_error(): void
    {
        $this->submit($this->form(['alamat' => '']))->assertRedirect('/warga/create')->assertSessionHasErrors('alamat');

        $old = $this->restored();
        $this->assertSame('Keluarga </script> Uji', $old['nama']);
        $this->assertSame('Milik Sendiri', $old['statusRumah']);
        $this->assertSame(['Asma'], $old['penyakitKronis']);
        $this->assertSame(['Anggota Satu', 'Anggota Dua'], $old['anggota_nama']);
        // Unticked on purpose although the empty form ticks it by default.
        $this->assertArrayNotHasKey('ikutSampah', $old);
        $this->assertArrayNotHasKey('_token', $old);
    }

    public function test_empty_form_has_nothing_to_restore(): void
    {
        $this->actingAs($this->secretary);
        $this->assertNull($this->restored());
    }

    public function test_invalid_member_nik_saves_neither_family_nor_members(): void
    {
        $this->submit($this->form(['anggota_nik' => [self::NIK, '123']]))->assertSessionHasErrors('anggota');

        $this->assertSame(0, Keluarga::count());
        $this->assertSame(0, Anggota::count());

        // Correcting the number and sending again must work: no half-saved twin.
        $this->submit($this->form(['anggota_nik' => [self::NIK, '']]))->assertSessionHasNoErrors();
        $this->assertSame(1, Keluarga::count());
        $this->assertSame(2, Anggota::count());
    }

    public function test_member_without_gender_or_status_is_rejected_instead_of_crashing(): void
    {
        $this->submit($this->form(['anggota_jk' => ['P', '']]))->assertSessionHasErrors('anggota');
        $this->submit($this->form(['anggota_status' => ['', 'Anak']]))->assertSessionHasErrors('anggota');

        $this->assertSame(0, Keluarga::count());
    }

    public function test_same_nik_twice_in_one_form_is_rejected(): void
    {
        $this->submit($this->form(['anggota_nik' => [self::NIK, self::NIK]]))->assertSessionHasErrors('anggota');
        $this->submit($this->form(['nik' => self::NIK, 'anggota_nik' => [self::NIK, '']]))->assertSessionHasErrors('anggota');

        $this->assertSame(0, Keluarga::count());
    }

    public function test_failure_while_saving_members_rolls_back_family_and_files(): void
    {
        Anggota::creating(fn () => throw new \RuntimeException('simulated'));

        $this->submit($this->form(['fotoRumah' => UploadedFile::fake()->image('rumah.jpg')]))->assertServerError();

        $this->assertSame(0, Keluarga::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
