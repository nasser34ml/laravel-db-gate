<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('db-gate.recording.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('db_gate_investigations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('token_id');
            $table->string('owner_type');
            $table->string('owner_id');
            $table->string('profile', 40);
            $table->string('tenant')->nullable();
            $table->string('resource', 64)->nullable();
            $table->string('resource_key')->nullable();
            $table->string('policy_version', 12);
            $table->text('purpose');
            $table->string('reference')->nullable();
            $table->unsignedInteger('rows_used')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['token_id', 'expires_at']);
            $table->index(['owner_type', 'owner_id']);
        });

        // Only for people whose 2FA is not already in the app (see db-gate:two-factor).
        $schema->create('db_gate_two_factor', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type');
            $table->string('owner_id');
            $table->text('secret');
            $table->timestamps();
            $table->unique(['owner_type', 'owner_id']);
        });

        $schema->create('db_gate_calls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('investigation_id')->nullable()->index();
            $table->string('token_id')->nullable();
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->string('profile', 40)->nullable();
            $table->string('tenant')->nullable();
            $table->string('transport', 10);
            $table->string('operation', 40);
            $table->string('status', 10)->default('started');
            $table->string('reason', 60)->nullable();
            $table->json('resources')->nullable();
            $table->text('shape')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('suppressed')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->longText('request')->nullable();
            $table->longText('response')->nullable();
            $table->timestamps();
            $table->index(['created_at', 'status']);
            $table->index(['tenant', 'created_at']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('db_gate_calls');
        $schema->dropIfExists('db_gate_two_factor');
        $schema->dropIfExists('db_gate_investigations');
    }
};
