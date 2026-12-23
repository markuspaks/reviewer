<?php

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\AgentFile;
use App\Models\PullRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\Bitbucket;
use App\Services\Jira;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConfigurationController extends Controller
{
    public function index(Request $request, Bitbucket $bitbucket, Jira $jira): View
    {
        $manageUsers = $request->user()->can(Permission::USERS_MANAGE);
        $logins = $manageUsers ? User::with('roles')->get()->keyBy(fn(User $user) => trim($user->uuid, '{}')) : collect();

        return view('configuration.index', [
            'users' => $manageUsers ? $bitbucket->getAllUsers() : [],
            'logins' => $logins,
            'roles' => Role::LABELS,
            'roleDescriptions' => Role::DESCRIPTIONS,
            'assigneeSource' => Setting::assigneeSource(),
            'jiraConfigured' => $jira->isConfigured(),
            'jiraDefaultUrl' => config('services.jira.url'),
            'jiraSites' => $jira->workspaceSites(),
            'jiraProjects' => $request->user()->can(Permission::CONFIGURATION_VIEW) ? $this->projectOptions($jira) : [],
            'workspaces' => array_values(array_unique(array_map(fn($repository) => explode('/', $repository, 2)[0], AgentFile::knownRepositories()))),
        ]);
    }

    public function update(Request $request, Jira $jira): RedirectResponse
    {
        $request->validate([
            'assignee_source' => ['required', Rule::in(PullRequest::ASSIGNEE_SOURCES)],
            'jira_sites' => ['nullable', 'array'],
            'jira_sites.*' => ['nullable', 'url:https', 'max:255'],
            'jira_projects' => ['nullable', 'array'],
            'jira_projects.*.site' => ['required', 'string', Rule::in($jira->siteUrls())],
            'jira_projects.*.prefixes' => ['nullable', 'array'],
            'jira_projects.*.prefixes.*' => ['string', 'distinct', 'regex:/^[A-Z][A-Z0-9_]+$/'],
        ], [
            'jira_sites.*.url' => 'Use the site address, e.g. https://example.atlassian.net.',
        ]);
        Setting::setValue(Setting::ASSIGNEE_SOURCE, $request->input('assignee_source'));

        // Only workspaces with their own site are stored; the rest use JIRA_URL.
        $sites = [];
        foreach ($request->input('jira_sites', []) as $workspace => $url) {
            $url = rtrim(trim((string) $url), '/');
            if ($url !== '' && $url !== rtrim((string) config('services.jira.url'), '/')) {
                $sites[$workspace] = $url;
            }
        }
        $sitesChanged = $sites !== $jira->workspaceSites();
        Setting::setValue(Jira::SITES, json_encode($sites, JSON_UNESCAPED_SLASHES));

        // No projects chosen means all of them. Sites that aren't in the form keep theirs.
        $projects = array_column($request->input('jira_projects', []), 'prefixes', 'site')
            + array_diff_key($jira->siteProjects(), array_flip(array_column($request->input('jira_projects', []), 'site')));
        $projects = array_intersect_key(array_filter($projects), array_flip($jira->siteUrls()));
        $projectsChanged = $projects != $jira->siteProjects();
        Setting::setValue(Jira::PROJECTS, json_encode($projects, JSON_UNESCAPED_SLASHES));

        return redirect()->to(url('configuration') . '#settings')->with('status', $sitesChanged
            ? 'Saved. Tickets from the changed Jira sites are read on the next full sync, within '
                . config('reviewer.full_sync_minutes') . ' minutes.'
            : ($projectsChanged ? 'Saved. The next sync reads the tickets of the chosen projects.' : 'Saved.'));
    }

    /**
     * The projects to choose from per Jira site, read from Jira, and those chosen.
     *
     * @return list<array{site: string, options: array<string, string>, selected: string[], available: bool}> options
     *         are project names per prefix; without Jira only the chosen ones, by prefix
     */
    protected function projectOptions(Jira $jira): array
    {
        return array_map(function (string $site) use ($jira) {
            $selected = $jira->siteProjects()[$site] ?? [];
            $projects = $jira->isConfigured() ? $jira->fetchProjects($site) : null;

            return [
                'site' => $site,
                // A chosen project that is gone from Jira stays in the list, so that it can be deselected.
                'options' => ($projects ?? []) + array_fill_keys($selected, $projects === null ? '' : 'not found in Jira'),
                'selected' => $selected,
                'available' => $projects !== null,
            ];
        }, $jira->siteUrls());
    }
}
