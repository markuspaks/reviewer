@extends('layouts.main')

@section('title', 'Configuration')

@section('content')

    @include('configuration.account')

    @include('configuration.mcp')

    @can(\App\Auth\Permission::CONFIGURATION_VIEW)
    <section class="box" id="settings">
    <h2 class="subtitle is-5">Settings</h2>
    <form action="{{ url('configuration') }}" method="post">
        @csrf
        @method('PUT')

        <div class="field">
            <label class="label">Assignee source</label>
            <div class="control">
                <label class="radio">
                    <input type="radio" name="assignee_source" value="{{ \App\Models\PullRequest::ASSIGNEE_SOURCE_JIRA }}"
                           @checked($assigneeSource === \App\Models\PullRequest::ASSIGNEE_SOURCE_JIRA) @cannot(\App\Auth\Permission::CONFIGURATION_UPDATE) disabled @endcannot>
                    Jira
                </label>
                <label class="radio">
                    <input type="radio" name="assignee_source" value="{{ \App\Models\PullRequest::ASSIGNEE_SOURCE_BITBUCKET }}"
                           @checked($assigneeSource === \App\Models\PullRequest::ASSIGNEE_SOURCE_BITBUCKET) @cannot(\App\Auth\Permission::CONFIGURATION_UPDATE) disabled @endcannot>
                    Bitbucket
                </label>
            </div>
            <p class="help">
                Jira: the assignee of the issue in the pull request title or branch (e.g. ABC-123).
                Bitbucket: reviewers who haven't approved yet.
                Pull requests without a Jira issue or assignee always use Bitbucket.
            </p>
            @if($assigneeSource === \App\Models\PullRequest::ASSIGNEE_SOURCE_JIRA && !$jiraConfigured)
                <p class="help is-danger">
                    Jira isn't set up: add JIRA_URL, JIRA_EMAIL and JIRA_API_TOKEN to .env. Until then, Bitbucket is used.
                </p>
            @endif
            @error('assignee_source')
                <p class="help is-danger">{{ $message }}</p>
            @enderror
        </div>

        <div class="field jira-sites">
            <label class="label">Jira site per workspace</label>
            <p class="help">
                Where each Bitbucket workspace's tickets are, for assignees, ticket links and agents.
                Leave empty to use the default ({{ $jiraDefaultUrl ?: 'JIRA_URL is not set' }}).
                The Jira login (JIRA_EMAIL, JIRA_API_TOKEN) must be able to open each site.
            </p>
            @foreach($workspaces as $workspace)
                <div class="field is-horizontal">
                    <div class="field-label is-small"><label class="label" for="jira-site-{{ $workspace }}">{{ $workspace }}</label></div>
                    <div class="field-body">
                        <input class="input is-small" type="url" id="jira-site-{{ $workspace }}" name="jira_sites[{{ $workspace }}]"
                               value="{{ old("jira_sites.$workspace", $jiraSites[$workspace] ?? '') }}"
                               placeholder="{{ $jiraDefaultUrl }}" @cannot(\App\Auth\Permission::CONFIGURATION_UPDATE) readonly @endcannot>
                    </div>
                </div>
                @error("jira_sites.$workspace") <p class="help is-danger">{{ $message }}</p> @enderror
            @endforeach
        </div>

        <div class="field jira-sites">
            <label class="label">Projects to sync per Jira site</label>
            <p class="help">
                Select none to sync every project. Tickets of other projects don't show on the Develop and Reviews pages
                or in the emails.
            </p>
            @foreach($jiraProjects as $i => $project)
                @php $selected = old('assignee_source') === null ? $project['selected'] : old("jira_projects.$i.prefixes", []); @endphp
                <div class="field is-horizontal">
                    <div class="field-label is-small"><span class="label">{{ parse_url($project['site'], PHP_URL_HOST) }}</span></div>
                    <div class="field-body">
                        <input type="hidden" name="jira_projects[{{ $i }}][site]" value="{{ $project['site'] }}">
                        <details class="multi-select js-multi-select">
                            <summary class="input is-small" data-empty="All projects"
                                     aria-label="Projects to sync from {{ parse_url($project['site'], PHP_URL_HOST) }}">{{ implode(', ', $selected) ?: 'All projects' }}</summary>
                            <div class="multi-select-options box">
                                @foreach($project['options'] as $prefix => $name)
                                    <label class="checkbox">
                                        <input type="checkbox" name="jira_projects[{{ $i }}][prefixes][]" value="{{ $prefix }}"
                                               @checked(in_array($prefix, $selected, true)) @cannot(\App\Auth\Permission::CONFIGURATION_UPDATE) disabled @endcannot>
                                        <strong>{{ $prefix }}</strong> {{ $name }}
                                    </label>
                                @endforeach
                            </div>
                        </details>
                    </div>
                </div>
                @if(!$project['available'])
                    <p class="help is-warning">The projects couldn't be read from Jira, so only the selected ones are listed.</p>
                @endif
                @error("jira_projects.$i.*") <p class="help is-danger">{{ $message }}</p> @enderror
            @endforeach
        </div>

        @can(\App\Auth\Permission::CONFIGURATION_UPDATE)
            <div class="has-text-right">
                <button class="button is-success">Save</button>
            </div>
        @endcan
    </form>
    </section>
    @endcan

    @can(\App\Auth\Permission::USERS_MANAGE)
    <section class="box" id="users">
    <h2 class="subtitle is-5">Logins and roles</h2>
    <p class="help">
        A member with an email can log in (set their password with <code>php artisan reviewer:user</code>). Their roles
        say what they may do; a member can have several. The last configuration manager can't lose that role.
    </p>
    <details class="role-descriptions">
        <summary>What each role allows</summary>
        <ul>
            @foreach($roles as $role => $label)
                <li><strong>{{ $label }}</strong>: {{ $roleDescriptions[$role] }}</li>
            @endforeach
        </ul>
    </details>
    @error('users') <p class="help is-danger">{{ $message }}</p> @enderror
    @error('users.*.email') <p class="help is-danger">{{ $message }}</p> @enderror
    @error('users.*.roles.*') <p class="help is-danger">{{ $message }}</p> @enderror

    <form action="{{ url('configuration/users') }}" method="post">
        @csrf
        @method('PUT')

        <table class="table is-fullwidth is-narrow user-roles">
            <thead>
                <tr>
                    <th></th>
                    <th>Member</th>
                    <th>Login email</th>
                    @foreach($roles as $role => $label)
                        <th class="has-text-centered"><abbr title="{{ $roleDescriptions[$role] }}">{{ $label }}</abbr></th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
            @foreach($users as $user)
                @php
                    $uuid = trim($user['uuid'], '{}');
                    $login = $logins[$uuid] ?? null;
                    $userRoles = old("users.$uuid.roles", $login?->roleNames() ?? []);
                @endphp
                <tr>
                    <td>
                        <img class="avatar" src="{{ $user['links']['avatar']['href'] }}" alt="{{ $user['nickname'] }}" title="{{ $user['nickname'] }}">
                    </td>
                    <td>{{ $user['nickname'] }}</td>
                    <td>
                        <input type="hidden" name="users[{{ $uuid }}][uuid]" value="{{ $uuid }}">
                        <input type="hidden" name="users[{{ $uuid }}][name]" value="{{ $user['nickname'] }}">
                        <input class="input is-small" type="email" name="users[{{ $uuid }}][email]" value="{{ old("users.$uuid.email", $user['email']) }}"
                               aria-label="Login email of {{ $user['nickname'] }}">
                    </td>
                    @foreach($roles as $role => $label)
                        <td class="has-text-centered">
                            <input type="checkbox" name="users[{{ $uuid }}][roles][]" value="{{ $role }}" @checked(in_array($role, $userRoles, true))
                                   aria-label="{{ $label }}: {{ $user['nickname'] }}" @cannot(\App\Auth\Permission::ROLES_ASSIGN) disabled @endcannot>
                        </td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>

        <div class="has-text-right">
            <button class="button is-success">Save logins and roles</button>
        </div>
    </form>
    </section>
    @endcan

@endsection
