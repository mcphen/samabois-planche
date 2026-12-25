<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Opérations reçues des applications desktop, pour ne jamais les appliquer deux fois. */
    public function up(): void
    {
        Schema::create('desktop_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('op_id')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('method', 10);
            $table->string('path');
            $table->unsignedSmallInteger('status');
            $table->longText('result')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_operations');
    }
};
