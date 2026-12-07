<?php

namespace Tests\Feature;

use App\Mcp\Servers\ReviewerServer;
use App\Mcp\Tools\SaveAgentFile;
use App\Models\AgentFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A file's kind (code or review) is stored: chosen on the Files page, passed to save_agent_file or taken from the name.
 */
class AgentFileKindTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_agent_file_stores_the_given_kind(): void
    {
        ReviewerServer::actingAs($this->user())
            ->tool(SaveAgentFile::class, ['name' => 'rules.md', 'kind' => 'review', 'content' => 'RULE', 'model' => 'M', 'effort' => 'low'])
            ->assertOk()
            ->assertSee('kind review');

        $this->assertSame('review', AgentFile::where('name', 'rules.md')->value('kind'));
    }

    public function test_save_agent_file_takes_the_kind_of_a_new_file_from_its_name(): void
    {
        $server = ReviewerServer::actingAs($this->user());
        $save = fn(string $name) => $server->tool(SaveAgentFile::class, ['name' => $name, 'content' => 'RULE', 'model' => 'M', 'effort' => 'low'])->assertOk();

        $save('code-style.md');
        $save('Review-tests.md');
        $save('notes.md');

        $this->assertSame('code', AgentFile::where('name', 'code-style.md')->value('kind'));
        $this->assertSame('review', AgentFile::where('name', 'Review-tests.md')->value('kind'));
        $this->assertSame('code', AgentFile::where('name', 'notes.md')->value('kind'));
    }

    public function test_save_agent_file_keeps_the_kind_of_an_existing_file_unless_one_is_passed(): void
    {
        AgentFile::create(['name' => 'rules.md', 'kind' => 'review', 'content' => 'OLD']);
        $server = ReviewerServer::actingAs($this->user());

        $server->tool(SaveAgentFile::class, ['name' => 'rules.md', 'mode' => 'append', 'content' => 'MORE', 'model' => 'M', 'effort' => 'low'])->assertOk();
        $this->assertSame('review', AgentFile::where('name', 'rules.md')->value('kind'));

        $server->tool(SaveAgentFile::class, ['name' => 'rules.md', 'mode' => 'replace', 'kind' => 'review', 'content' => 'NEW', 'model' => 'M', 'effort' => 'low'])->assertOk();
        $this->assertSame('review', AgentFile::where('name', 'rules.md')->value('kind'));
    }

    public function test_save_agent_file_rejects_an_unknown_kind(): void
    {
        ReviewerServer::actingAs($this->user())
            ->tool(SaveAgentFile::class, ['name' => 'rules.md', 'kind' => 'dev', 'content' => 'RULE', 'model' => 'M', 'effort' => 'low'])
            ->assertHasErrors(['The kind is "code" or "review".']);
    }

    public function test_the_files_page_saves_and_shows_the_kind(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post('/files', ['repository' => '', 'name' => 'rules.md', 'kind' => 'code', 'content' => 'RULE'])
            ->assertRedirect();
        $file = AgentFile::where('name', 'rules.md')->firstOrFail();
        $this->assertSame('code', $file->kind);

        $this->actingAs($user)->get('/files')->assertOk()->assertSee('Code: everyone');

        $this->actingAs($user)->put("/files/{$file->id}", ['repository' => '', 'name' => 'rules.md', 'kind' => 'review', 'content' => 'RULE'])
            ->assertRedirect();
        $this->assertSame('review', $file->fresh()->kind);

        $this->actingAs($user)->from('/files')->post('/files', ['repository' => '', 'name' => 'other.md', 'kind' => 'dev', 'content' => 'RULE'])
            ->assertSessionHasErrors(['kind' => 'Choose a kind from the list.']);
    }

    protected function user(): User
    {
        $user = new User(['name' => 'Jane', 'email' => 'jane@example.com']);
        $user->uuid = '0b2f1c7e-1111-4222-8333-444455556666';
        $user->save();

        return $user;
    }
}
