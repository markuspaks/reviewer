<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Jira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class JiraProjectsConfigurationTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function tearDown(): void
    {
        // Settings are kept in memory between tests.
        foreach ([Jira::SITES, Jira::PROJECTS, Setting::ASSIGNEE_SOURCE] as $setting) {
            Setting::setValue($setting, null);
        }
        parent::tearDown();
    }

    public function test_all_projects_of_each_site_are_offered_and_the_chosen_ones_saved(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));
        Setting::setValue(Jira::PROJECTS, json_encode(['https://other.atlassian.net' => ['OTH']]));
        Http::fake([
            'acme.atlassian.net/*startAt=0' => Http::response(['isLast' => false, 'values' => [['key' => 'ABC', 'name' => 'Alpha'], ['key' => 'SD', 'name' => 'Service Desk']]]),
            'acme.atlassian.net/*startAt=2' => Http::response(['isLast' => true, 'values' => [['key' => 'XYZ', 'name' => 'Omega']]]),
            'other.atlassian.net/*' => Http::response(['isLast' => true, 'values' => [['key' => 'OTH', 'name' => 'Other project']]]),
        ]);

        $this->actingAs($this->user())->put('configuration', [
            'assignee_source' => 'jira',
            'jira_sites' => ['other' => 'https://other.atlassian.net'],
            'jira_projects' => [
                ['site' => 'https://acme.atlassian.net', 'prefixes' => ['ABC', 'XYZ']],
                ['site' => 'https://other.atlassian.net'],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved. The next sync reads the tickets of the chosen projects.');

        $this->assertSame(['https://acme.atlassian.net' => ['ABC', 'XYZ']], app(Jira::class)->siteProjects());
        $page = $this->get('configuration')->assertOk()->assertSee(['Alpha', 'Service Desk', 'Omega', 'Other project', '>ABC, XYZ<', '>All projects<'], false);
        $this->assertSame(['ABC', 'XYZ'], $page->viewData('jiraProjects')[0]['selected']);
    }

    public function test_the_same_prefix_can_be_chosen_on_two_sites(): void
    {
        config(['services.jira.url' => 'https://acme.atlassian.net']);
        Setting::setValue(Jira::SITES, json_encode(['other' => 'https://other.atlassian.net']));

        $this->actingAs($this->user())->put('configuration', [
            'assignee_source' => 'jira',
            'jira_sites' => ['other' => 'https://other.atlassian.net'],
            'jira_projects' => [
                ['site' => 'https://acme.atlassian.net', 'prefixes' => ['ABC', 'SD']],
                ['site' => 'https://other.atlassian.net', 'prefixes' => ['SD']],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['https://acme.atlassian.net' => ['ABC', 'SD'], 'https://other.atlassian.net' => ['SD']], app(Jira::class)->siteProjects());
    }

    public function test_chosen_projects_stay_listed_when_jira_cannot_be_reached(): void
    {
        config(['services.jira' => ['url' => 'https://acme.atlassian.net', 'email' => 'bot@example.com', 'api_token' => 'test']]);
        Setting::setValue(Jira::PROJECTS, json_encode(['https://acme.atlassian.net' => ['ABC']]));
        Http::fake(['*' => Http::response('', 503)]);

        $this->actingAs($this->user())->get('configuration')->assertOk()
            ->assertSee('value="ABC"', false)
            ->assertSee("The projects couldn't be read from Jira", false);
    }
}
