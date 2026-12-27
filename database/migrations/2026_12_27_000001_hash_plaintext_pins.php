<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Hash the PINs that legacy accounts still store as plaintext, so login only
 * ever compares hashes. Every owner keeps the PIN they already use.
 *
 * Repeatable: hashed and empty PINs are skipped and each row is committed on
 * its own, so an interrupted run can simply be started again. Prints counts
 * only, never a PIN or a username.
 */
return new class extends Migration
{
    // One transaction around slow bcrypt work would hold locks on `users` and
    // lose all progress on an interruption.
    public $withinTransaction = false;

    public function up(): void
    {
        $hashed = $relabelled = $empty = $unknown = 0;

        // Query builder, not the model: every tenant, without scopes or hooks.
        foreach (DB::table('users')->orderBy('id')->select('id', 'pin')->lazyById(200) as $row) {
            $pin = (string) $row->pin;

            if ($pin === '') {
                // Never could log in. Hashing '' would invent a credential.
                $empty++;
            } elseif (Hash::isHashed($pin)) {
                continue;
            } elseif (preg_match('/^\$2[ab]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $pin)) {
                // Bcrypt written by a non-PHP library. Same hash, but PHP only
                // recognises the $2y$ label, so Hash::check would refuse it.
                $relabelled += DB::table('users')->where('id', $row->id)->where('pin', $pin)
                    ->update(['pin' => '$2y$'.substr($pin, 4)]);
            } elseif (str_starts_with($pin, '$')) {
                // Looks like a hash from another system; rewriting it would destroy it.
                $unknown++;
            } else {
                // Guard on the old value: a PIN changed meanwhile must win.
                $hashed += DB::table('users')->where('id', $row->id)->where('pin', $pin)
                    ->update(['pin' => Hash::make($pin)]);
            }
        }

        echo "  PIN polos di-hash: {$hashed}; label bcrypt disamakan: {$relabelled}; PIN kosong: {$empty}; format tidak dikenal: {$unknown}.\n";
    }

    /** Hashing cannot be reversed; the previous code also accepts hashed PINs. */
    public function down(): void {}
};
