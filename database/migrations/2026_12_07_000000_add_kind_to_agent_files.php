<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What kind of work a file is for: "code" (what correct code looks like; everyone gets it) or "review" (how to review;
     * reviewing agents only). Existing files get their kind from the name prefix they used so far: review-* is review,
     * anything else code.
     */
    public function up(): void
    {
        Schema::table('agent_files', function (Blueprint $table) {
            $table->string('kind', 10)->default('code')->after('name');
        });

        DB::table('agent_files')->where('name', 'like', 'review-%')->update(['kind' => 'review']);
    }

    public function down(): void
    {
        Schema::table('agent_files', fn(Blueprint $table) => $table->dropColumn('kind'));
    }
};
