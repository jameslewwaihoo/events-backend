<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateWeddingWishesTable extends Migration
{
    public function up()
    {
        Schema::create('wedding_wishes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->uuid('submission_id');
            $table->string('name', 100);
            $table->text('message');
            $table->timestamp('created_at');
            $table->unique(['event_id', 'submission_id']);
            $table->index(['event_id', 'id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('wedding_wishes');
    }
}
