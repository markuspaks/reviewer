<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each member can see: the Bitbucket workspaces they are a member of and the Jira projects they may browse.
 * Both are filled by the full sync, and nobody sees a workspace or project before it has run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bitbucket_users', function (Blueprint $table) {
            $table->json('workspaces')->nullable();
        });

        Schema::create('jira_projects', function (Blueprint $table) {
            $table->id();
            $table->string('site');
            $table->string('key');
            $table->json('account_ids');
            $table->timestamps();

            $table->unique(['site', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_projects');
        Schema::table('bitbucket_users', function (Blueprint $table) {
            $table->dropColumn('workspaces');
        });
    }
};
