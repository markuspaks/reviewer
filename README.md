# Reviewer

Pull request review tool for Bitbucket Cloud, with Jira assignees and an MCP server for AI agents.

## Setup

```bash
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Set the database (`DB_*`) and mail (`MAIL_*`) settings in `.env`, then add the Bitbucket and Jira credentials below.

## Bitbucket API token (app account)

The sync (`php artisan reviewer:sync`) and MCP agents use one shared Atlassian account. It must be a member of every
workspace whose pull requests you want to see.

1. Sign in to Atlassian as that account and open
   [API tokens](https://id.atlassian.com/manage-profile/security/api-tokens).
2. Choose **Create API token with scopes**, give it a name and an expiry date.
3. Pick the **Bitbucket** app and these scopes:
   - `read:user:bitbucket`
   - `read:workspace:bitbucket`
   - `read:repository:bitbucket`
   - `read:pullrequest:bitbucket`
   - `read:pipeline:bitbucket`
4. Copy the token (it's shown only once) into `.env`:

   ```dotenv
   BITBUCKET_EMAIL=bot@example.com      # the Atlassian account's email
   BITBUCKET_API_TOKEN=ATATT...
   ```

## Jira API token

Used to find each pull request's assignee from the Jira issue in its title or branch (e.g. `ABC-123`).
Without it, assignees come from Bitbucket reviewers.

1. Sign in as an Atlassian account that can browse the Jira projects and open
   [API tokens](https://id.atlassian.com/manage-profile/security/api-tokens).
2. Choose **Create API token** (the classic one, without scopes — the app calls the Jira site URL directly, which
   scoped tokens don't support).
3. Copy the token into `.env`:

   ```dotenv
   JIRA_URL=https://your-site.atlassian.net
   JIRA_EMAIL=bot@example.com
   JIRA_API_TOKEN=ATATT...
   ```

If a workspace uses another Jira site, set it under **Jira site per workspace** on the Configuration page. The same
account must be able to open every site.

To sync only some projects of a site, select them under **Projects to sync per Jira site**.

## First sync

Users are linked to Bitbucket workspace members, so sync before creating any:

```bash
php artisan reviewer:sync --full
```

## Users and roles

There's no sign-up page; create logins on the command line. The email is what they log in with. A new login is linked
to a Bitbucket member: the one whose Atlassian account Jira finds by that email, or else `--member`, their Bitbucket
nickname or display name (as synced). Jira finds only the people that `JIRA_EMAIL` may search for, so pass `--member`
when it doesn't.

```bash
# Find the member by the email in Jira and ask for the password interactively (when Jira doesn't find them, pick the
# member from a list)
php artisan reviewer:user jane@example.com

# Name the member yourself
php artisan reviewer:user jane@example.com --member=jane

# Generate a password and print it
php artisan reviewer:user jane@example.com --member=jane --generate

# Choose the roles (replacing the current ones); --keep-password changes only the roles
php artisan reviewer:user jane@example.com --member=jane --role=reviewer --role=code-rules-manager
php artisan reviewer:user jane@example.com --keep-password --role=developer
```

Running it again for an existing email sets a new password.

What a user may do comes from their roles; a user can have several. The first login of an installation gets every role,
later new logins are reviewers unless `--role` says otherwise. A configuration manager changes logins and roles on the
Configuration page (there is always at least one configuration manager).

| Role | May | In the UI | Through MCP |
|---|---|---|---|
| `developer` | See the tickets that aren't in review; develop tickets and self-review the changes; read open pull requests, diffs and comments; comment on tickets in Jira | Develop page; own account; review pages read-only (with a Bitbucket token) | `develop_ticket`, `self_review`, `get_pull_request*`, `add_ticket_comment` |
| `reviewer` | Review tickets: the list, open pull requests, earlier review comments, unsent comments, sending them, approving, editing pending comments, resolving threads; comment on tickets in Jira; read the files for agents | Pull request list, review pages, Files page read-only | `review_ticket`, `get_pull_request*`, `get_previous_comments`, `*_review_comment`, `resolve_comment_thread`, `add_ticket_comment`, `list_agent_files` |
| `code-rules-manager` | Read the files for agents and earlier review comments; add, change and delete *code* files | Files page | `list_agent_files`, `get_previous_comments`, `save_agent_file` for *code* files |
| `review-rules-manager` | Read the files for agents and earlier review comments; add, change and delete *review* files | Files page | `list_agent_files`, `get_previous_comments`, `save_agent_file` for *review* files |
| `configuration-manager` | Change the configuration (assignee source, Jira sites), member logins and their roles; send notification emails | Configuration page | nothing |

Roles say what a user may do; to which workspaces and projects comes from their Atlassian account, see
[What a user sees](#what-a-user-sees).

Each action has one permission (`app/Auth/Permission.php`), the same in the UI and through MCP: reading a diff on the
review page and with `get_pull_request_diff` is one action. Which role holds which is in `config/permissions.php`.
An MCP token acts as its user: the agent is given only the tools whose permission the user has, and the tools refuse a
call without it.

## What a user sees

A user sees here what their Atlassian account sees in Bitbucket and Jira, in the UI and through MCP alike:

- **Bitbucket workspaces** they are a member of: pull requests, review pages, earlier review comments and the
  repository files for agents of those workspaces. The rest is left out of the lists and refused when asked for
  (the review page answers 403, an MCP tool with an error naming the workspace).
- **Jira projects** they may browse (the *Browse projects* permission): tickets on the Reviews and Develop pages,
  in the notification emails and in the ticket tools (`review_ticket`, `develop_ticket`, `self_review`,
  `add_ticket_comment`). A ticket in review of a project they may not browse isn't listed, also when they are a member
  of the workspace of its pull requests.

Global files for agents are everyone's. The reviewer counters on the Reviews page show the members who share a
workspace with the user. Each user finds their workspaces and projects under **What you see** on the Configuration
page.

The full sync (every `full_sync_minutes` of `config/reviewer.php`) reads the members of each workspace and who may
browse each Jira project that has synced issues; a quick sync reads it for projects that are new. So a change in
Bitbucket or Jira takes effect here within that time. Unknown means no: after upgrading to this, run
`php artisan migrate` and `php artisan reviewer:sync --full`, since nobody sees a workspace or project before that.
For a ticket of a project without synced issues, Jira is asked when an agent asks for the ticket.

`JIRA_EMAIL` needs the *Browse users and groups* global permission in Jira for this (it has it by default). Without
it nobody is given Jira tickets.

It goes by workspace and project: a repository that only some members of a workspace may open in Bitbucket is listed
for all of them here, though its review page still reads the diff with the user's own Bitbucket token.

## Reviews page

Lists the Jira tickets in review (`review_statuses` in `config/reviewer.php`) with their open pull requests, also tickets
that have none. Open pull requests of tickets in another status aren't listed.

## Develop page

Lists the unfinished tickets of the synced projects that `JIRA_EMAIL` can browse, except those in review
(`review_statuses` in `config/reviewer.php`). It opens with the user's own tickets; the sync refreshes them.

## Scheduler

Add the Laravel scheduler to cron. It runs `reviewer:sync` every five minutes and `send-emails` at 08:00 on weekdays
(everyone's assigned tickets in review, as on the Reviews page).

```cron
* * * * * cd /path/to/reviewer && php artisan schedule:run >> /dev/null 2>&1
```
