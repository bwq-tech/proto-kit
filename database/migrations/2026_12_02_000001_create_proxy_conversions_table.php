<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_conversions', function (Blueprint $table) {
            $table->id();
            $table->char('client_uuid', 36)->index();
            $table->string('token', 32)->unique();
            $table->string('title', 120);
            $table->longText('raw_input');
            $table->json('parsed_proxies');
            $table->json('invalid_lines')->nullable();
            $table->unsignedInteger('proxy_count')->default(0);
            $table->unsignedInteger('hit_count')->default(0);
            $table->timestamp('last_accessed_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index(
                ['client_uuid', 'deleted_at', 'expires_at', 'created_at'],
                'idx_client_active_history'
            );
            $table->index(['deleted_at', 'expires_at'], 'idx_prune_expired');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_conversions');
    }
};
