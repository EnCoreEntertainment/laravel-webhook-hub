<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('slug')->unique();
            $table->text('secret_encrypted');
            $table->string('signature_header')->default('X-Signature');
            $table->string('timestamp_header')->default('X-Timestamp');
            $table->unsignedInteger('tolerance_seconds')->default(300);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_sources');
    }
};
