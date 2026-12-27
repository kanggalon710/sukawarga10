<?php

namespace Tests\Feature;

use App\Models\Surat;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Letter numbers are unique per tenant, enforced by the database. The real
 * parallel case needs MySQL/MariaDB; SQLite has no row locks.
 */
class LetterNumberUniqueTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'surats_org_nomor_unique';

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->secretary = $this->pasangPeranSetaraLevel(User::create([
            'user_id' => 'u_unik', 'username' => 'ujiunik', 'namaLengkap' => 'Sekretaris Uji',
            'pin' => Hash::make('123456'), 'level' => 'sekretaris', 'status' => 'aktif',
        ]));
    }

    private function row(?string $number, ?int $org = 1): array
    {
        return [
            'surat_id' => 'SRT-'.uniqid('', true), 'kodeSurat' => 'SKD', 'tahun' => (int) date('Y'),
            'nomorUrut' => 1, 'nomorSurat' => $number, 'pemohon' => 'Pemohon Uji',
            'organization_id' => $org,
        ];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_27_000002_unique_letter_number_per_tenant.php');
    }

    private function requestLetter()
    {
        return $this->actingAs($this->secretary)->post('/surat', [
            'kodeSurat' => 'SKD', 'pemohon' => 'Pemohon Uji', 'keperluan' => 'Uji',
        ]);
    }

    public function test_database_refuses_a_second_letter_with_the_same_number_in_a_tenant(): void
    {
        DB::table('surats')->insert($this->row('001/SKD/RW10/2026'));
        // Another tenant and letters without a number are not affected.
        DB::table('surats')->insert($this->row('001/SKD/RW10/2026', 2));
        DB::table('surats')->insert([$this->row(null)]);
        DB::table('surats')->insert([$this->row(null)]);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('surats')->insert($this->row('001/SKD/RW10/2026'));
    }

    public function test_store_retries_when_the_number_is_taken_in_the_meantime(): void
    {
        new Surat; // boot first, so the tenant stamp runs before the listener below
        $attempts = 0;
        Surat::creating(function (Surat $letter) use (&$attempts) {
            if (++$attempts === 1) {
                // A manual edit claims this number between the check and the insert.
                DB::table('surats')->insert($this->row($letter->nomorSurat, $letter->organization_id));
            }
        });

        $this->requestLetter()->assertRedirect()->assertSessionHas('success');

        $this->assertSame(2, $attempts);
        $this->assertSame(1, Surat::where('pemohon', 'Pemohon Uji')->count());
    }

    public function test_edit_that_loses_the_race_shows_a_validation_error(): void
    {
        $this->requestLetter();
        $letter = Surat::sole();
        $target = '777/SKD/RW10/'.date('Y');
        Surat::updating(fn () => DB::table('surats')->insert($this->row($target, $letter->organization_id)));

        $this->actingAs($this->secretary)->put("/surat/{$letter->id}", [
            'pemohon' => 'Pemohon Uji', 'keperluan' => 'Uji', 'kodeSurat' => 'SKD', 'nomorSurat' => $target,
        ])->assertRedirect()->assertSessionHasErrors('nomorSurat');

        $this->assertNotSame($target, $letter->fresh()->nomorSurat);
    }

    public function test_migration_stops_on_duplicates_and_changes_nothing(): void
    {
        $this->migration()->down();
        DB::table('surats')->insert($this->row('005/SKD/RW10/2025'));
        DB::table('surats')->insert($this->row('005/SKD/RW10/2025'));
        DB::table('surats')->insert($this->row('006/SKD/RW10/2025'));
        $before = DB::table('surats')->orderBy('id')->get()->toJson();

        try {
            $this->migration()->up();
            $this->fail('The migration must stop on duplicates.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('005/SKD/RW10/2025', $e->getMessage());
            $this->assertStringNotContainsString('006/SKD/RW10/2025', $e->getMessage());
            $this->assertStringNotContainsString('Pemohon Uji', $e->getMessage());
        }

        $this->assertSame($before, DB::table('surats')->orderBy('id')->get()->toJson());
        $this->assertFalse(Schema::hasIndex('surats', self::INDEX));

        // Once the duplicate is resolved by hand, the same migration completes.
        DB::table('surats')->orderByDesc('id')->where('nomorSurat', '005/SKD/RW10/2025')
            ->limit(1)->update(['nomorSurat' => '005a/SKD/RW10/2025']);
        $this->migration()->up();
        $this->migration()->up();
        $this->assertTrue(Schema::hasIndex('surats', self::INDEX));
    }
}
