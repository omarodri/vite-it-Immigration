<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 74 — normalize existing client emails (trim + lowercase, '' → NULL).
 *
 * Safe against the (tenant_id, email, deleted_at) unique index: the column uses a
 * case-insensitive, PAD SPACE collation, so values differing only in case or
 * trailing spaces were already equal for the index. Leading spaces could in theory
 * merge two values, but active rows have deleted_at = NULL (never collides in MySQL)
 * and HTTP input was already trimmed by TrimStrings.
 * Includes soft-deleted rows on purpose (restore must compare normalized values).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('clients')
            ->whereNotNull('email')
            ->update(['email' => DB::raw("NULLIF(LOWER(TRIM(email)), '')")]);
    }

    public function down(): void
    {
        // Irreversible and harmless: original casing is not preserved.
    }
};
