<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Letter numbers become unique per tenant (organization_id + nomorSurat).
 *
 * Issued numbers are on printed letters, so duplicates are never renumbered
 * here: the migration stops, lists them, and leaves the table as it was. The
 * application also works without the index; the lock in SuratController still
 * serialises new numbers until the duplicates are resolved by hand.
 */
return new class extends Migration
{
    private const INDEX = 'surats_org_nomor_unique';

    private const LISTED = 20;

    public function up(): void
    {
        if (Schema::hasIndex('surats', self::INDEX)) {
            return;
        }

        // Grouped by the database so its collation decides what is equal, just
        // as the index will. Rows with a NULL in either column never collide.
        $duplicates = DB::table('surats')
            ->whereNotNull('organization_id')->whereNotNull('nomorSurat')
            ->groupBy('organization_id', 'nomorSurat')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('organization_id')->orderBy('nomorSurat')
            ->get(['organization_id', 'nomorSurat']);

        if ($duplicates->isNotEmpty()) {
            // Letter ids and numbers only, no applicant names.
            $list = $duplicates->take(self::LISTED)->map(function ($d) {
                $ids = DB::table('surats')->where('organization_id', $d->organization_id)
                    ->where('nomorSurat', $d->nomorSurat)->orderBy('id')->pluck('id')->implode(', ');

                return "  - organisasi #{$d->organization_id}, nomor {$d->nomorSurat}, id surat: {$ids}";
            })->implode("\n");

            throw new RuntimeException(
                "Migrasi dihentikan: {$duplicates->count()} nomor surat dipakai lebih dari satu surat. "
                ."Tidak ada data yang diubah.\n{$list}\n"
                .'Tentukan surat mana yang nomornya dikoreksi lewat menu Surat (Edit), lalu jalankan migrate lagi.'
            );
        }

        Schema::table('surats', function (Blueprint $table) {
            $table->unique(['organization_id', 'nomorSurat'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('surats', self::INDEX)) {
            Schema::table('surats', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
    }
};
