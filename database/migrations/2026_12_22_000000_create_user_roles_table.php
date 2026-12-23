<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Roles per user (App\Auth\Role). Users so far could do everything, so they all get every role as of this migration.
     */
    public function up(): void
    {
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_uuid')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->string('role', 40);
            $table->timestamps();

            $table->unique(['user_uuid', 'role']);
        });

        $now = now();
        foreach (DB::table('users')->pluck('uuid') as $uuid) {
            DB::table('user_roles')->insert(array_map(fn(string $role) => [
                'user_uuid' => $uuid, 'role' => $role, 'created_at' => $now, 'updated_at' => $now,
            ], ['developer', 'reviewer', 'code-rules-manager', 'review-rules-manager', 'configuration-manager']));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
    }
};
