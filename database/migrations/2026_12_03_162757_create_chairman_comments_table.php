<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chairman's comments (2026-12-03, the boss): an admin or the Head of Operations writes a comment on an RM's account;
 * the RM sees it on their dashboard, and the writer sees when it was read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chairman_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rm_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['rm_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chairman_comments');
    }
};
