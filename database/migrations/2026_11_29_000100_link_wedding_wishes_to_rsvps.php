<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LinkWeddingWishesToRsvps extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE wedding_wishes ADD COLUMN rsvp_id INTEGER REFERENCES rsvps(id) ON DELETE CASCADE');
        } else {
            Schema::table('wedding_wishes', function (Blueprint $table) {
                $table->foreignId('rsvp_id')->nullable()->constrained('rsvps')->cascadeOnDelete();
            });
        }

        Schema::table('wedding_wishes', function (Blueprint $table) {
            $table->unique('rsvp_id');
        });
    }

    public function down(): void
    {
        Schema::table('wedding_wishes', function (Blueprint $table) {
            $table->dropUnique(['rsvp_id']);
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE wedding_wishes DROP COLUMN rsvp_id');
            return;
        }

        Schema::table('wedding_wishes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rsvp_id');
        });
    }
}
