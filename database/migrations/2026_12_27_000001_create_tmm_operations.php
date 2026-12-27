<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tmm_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('server');
            $table->uuid('active')->nullable()->unique();
            $table->uuid('request')->unique();
            $table->unsignedBigInteger('actor');
            $table->string('state');
            $table->longText('plan');
            $table->uuid('backup')->nullable();
            // Set by requests of Wings: when it read the locked configuration, fetched our script and reported the end of the container.
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();
            $table->index(['server', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tmm_operations');
    }
};
