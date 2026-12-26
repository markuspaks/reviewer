<?php

namespace App\Auth;

use App\Models\AgentFile;

/**
 * Every action a user can take has its own permission, the same in the UI and through MCP: reading a pull request's
 * diff on the review page and with get_pull_request_diff is one action. Roles (Role) bundle them; the bundles are in
 * config/permissions.php. Each permission is a gate, so routes use can:<permission>, views @can and tools $user->can().
 */
final class Permission
{
    // Tickets and pull requests.
    /** The list of tickets that aren't in review: the Develop page. */
    public const TICKETS_LIST = 'tickets.list';
    /** Developing a ticket with an agent: develop_ticket. */
    public const TICKETS_DEVELOP = 'tickets.develop';
    /** Reviewing one's own changes while developing: self_review. */
    public const TICKETS_SELF_REVIEW = 'tickets.self-review';
    /** Starting a review of a ticket's pull requests with an agent: review_ticket. */
    public const TICKETS_REVIEW = 'tickets.review';
    /** Commenting on a ticket in Jira, as Reviewer's Jira account: add_ticket_comment. */
    public const TICKETS_COMMENT = 'tickets.comment';
    public const PULL_REQUESTS_LIST = 'pull-requests.list';
    /** Reading an open pull request, its diff and comments: the review page and the get_pull_request* tools. */
    public const PULL_REQUESTS_VIEW = 'pull-requests.view';
    /** Reading the review comments of a repository's earlier pull requests: get_previous_comments. */
    public const PULL_REQUESTS_HISTORY = 'pull-requests.history';
    public const PULL_REQUESTS_APPROVE = 'pull-requests.approve';
    /** Adding, editing and deleting own unsent comments: the review page and the *_review_comment tools. */
    public const COMMENTS_DRAFT = 'comments.draft';
    public const COMMENTS_PUBLISH = 'comments.publish';
    /** Editing and deleting own pending comments in Bitbucket's draft review: the review page. */
    public const COMMENTS_MANAGE = 'comments.manage';
    /** Resolving and reopening comment threads in Bitbucket: the review page and resolve_comment_thread. */
    public const COMMENTS_RESOLVE = 'comments.resolve';

    // Files for agents and the team settings.
    /** Reading the files: the Files page and list_agent_files. */
    public const AGENT_FILES_VIEW = 'agent-files.view';
    /** Adding, changing and deleting code files: the Files page and save_agent_file. */
    public const CODE_RULES_MANAGE = 'code-rules.manage';
    /** Adding, changing and deleting review files: the Files page and save_agent_file. */
    public const REVIEW_RULES_MANAGE = 'review-rules.manage';
    public const CONFIGURATION_VIEW = 'configuration.view';
    public const CONFIGURATION_UPDATE = 'configuration.update';
    /** Member logins (emails) on the Configuration page. */
    public const USERS_MANAGE = 'users.manage';
    /** Members' roles on the Configuration page. */
    public const ROLES_ASSIGN = 'roles.assign';
    public const NOTIFICATIONS_VIEW = 'notifications.view';
    public const NOTIFICATIONS_SEND = 'notifications.send';

    /** The permissions that give an MCP tool: a user with any of them can create an MCP token. */
    public const MCP_TOOLS = [
        self::TICKETS_DEVELOP,
        self::TICKETS_SELF_REVIEW,
        self::TICKETS_REVIEW,
        self::TICKETS_COMMENT,
        self::PULL_REQUESTS_VIEW,
        self::PULL_REQUESTS_HISTORY,
        self::COMMENTS_DRAFT,
        self::COMMENTS_RESOLVE,
        self::AGENT_FILES_VIEW,
        self::CODE_RULES_MANAGE,
        self::REVIEW_RULES_MANAGE,
    ];

    /**
     * Gates that follow from the permissions above, for the own-account sections: an MCP token is for users with any
     * of MCP_TOOLS, a Bitbucket token for those who act in Bitbucket.
     */
    public const MCP_CONNECT = 'mcp.connect';
    public const BITBUCKET_TOKEN = 'account.bitbucket-token';

    /**
     * @return string[] all permissions a role can hold
     */
    public static function all(): array
    {
        return array_values(array_filter(
            (new \ReflectionClass(self::class))->getConstants(),
            fn($permission) => is_string($permission) && !in_array($permission, [self::MCP_CONNECT, self::BITBUCKET_TOKEN], true),
        ));
    }

    public static function manageRules(string $kind): string
    {
        return $kind === AgentFile::KIND_REVIEW ? self::REVIEW_RULES_MANAGE : self::CODE_RULES_MANAGE;
    }
}
