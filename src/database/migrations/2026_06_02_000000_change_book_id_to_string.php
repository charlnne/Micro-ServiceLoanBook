<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migrate book_id column from unsignedBigInteger to VARCHAR(64).
 *
 * Background: book-service uses Open Library IDs like "OL82563W" (strings).
 * Existing rows with integer book_ids are auto-cast to string by MySQL.
 *
 * This migration is idempotent: if a fresh install ran the latest create_*
 * migrations, the column is already VARCHAR — `change()` will be a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Drop indexes that reference book_id before changing the column type
        // (some MySQL versions reject column type change while indexed).
        Schema::table('loans', function (Blueprint $table) {
            $table->dropIndex(['book_id']);
        });
        Schema::table('download_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'book_id']);
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->string('book_id', 64)->change();
            $table->index('book_id');
        });

        Schema::table('download_logs', function (Blueprint $table) {
            $table->string('book_id', 64)->change();
            $table->index(['user_id', 'book_id']);
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropIndex(['book_id']);
        });
        Schema::table('download_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'book_id']);
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->unsignedBigInteger('book_id')->change();
            $table->index('book_id');
        });

        Schema::table('download_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('book_id')->change();
            $table->index(['user_id', 'book_id']);
        });
    }
};
