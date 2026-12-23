<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two Jira sites can have the same issue key, so issues are identified by site and key. The table also gets every
 * unfinished issue, for the Develop page. It's a copy of Jira, so it is recreated empty and the next sync fills it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('jira_issues');
        Schema::create('jira_issues', function (Blueprint $table) {
            $table->id();
            $table->string('site');
            $table->string('key');
            $table->text('summary')->nullable();
            $table->string('status');
            $table->boolean('is_finished')->index();
            $table->string('type')->nullable();
            $table->string('priority')->nullable();
            $table->json('assignee')->nullable();
            $table->timestamp('issue_updated_on')->nullable();
            $table->timestamps();

            $table->unique(['site', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_issues');
        Schema::create('jira_issues', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('summary')->nullable();
            $table->json('assignee')->nullable();
            $table->timestamps();
        });
    }
};
