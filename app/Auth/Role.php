<?php

namespace App\Auth;

/**
 * The roles a user can hold, any number of them. What each allows is in config/permissions.php.
 */
final class Role
{
    public const DEVELOPER = 'developer';
    public const REVIEWER = 'reviewer';
    public const CODE_RULES_MANAGER = 'code-rules-manager';
    public const REVIEW_RULES_MANAGER = 'review-rules-manager';
    public const CONFIGURATION_MANAGER = 'configuration-manager';

    public const ALL = [
        self::DEVELOPER,
        self::REVIEWER,
        self::CODE_RULES_MANAGER,
        self::REVIEW_RULES_MANAGER,
        self::CONFIGURATION_MANAGER,
    ];

    public const LABELS = [
        self::DEVELOPER => 'Developer',
        self::REVIEWER => 'Reviewer',
        self::CODE_RULES_MANAGER => 'Code rules manager',
        self::REVIEW_RULES_MANAGER => 'Review rules manager',
        self::CONFIGURATION_MANAGER => 'Configuration manager',
    ];

    public const DESCRIPTIONS = [
        self::DEVELOPER => 'Sees the tickets to develop, develops them with an agent (develop_ticket, self_review) and reads pull requests, their diffs and comments; comments on tickets in Jira (add_ticket_comment). No pull request list, no review comments.',
        self::REVIEWER => 'Reviews pull requests, here and through MCP: the list, unsent comments, sending them, approving, resolving threads; comments on tickets in Jira (add_ticket_comment); reads the files for agents.',
        self::CODE_RULES_MANAGER => 'Reads the files for agents and earlier review comments; adds, changes and deletes the code files, on the Files page and with save_agent_file.',
        self::REVIEW_RULES_MANAGER => 'Reads the files for agents and earlier review comments; adds, changes and deletes the review files, on the Files page and with save_agent_file.',
        self::CONFIGURATION_MANAGER => 'Changes the configuration (assignee source, Jira sites), member logins and roles, and sends the notification emails.',
    ];

    /**
     * @return string[] the permissions of the role
     */
    public static function permissions(string $role): array
    {
        return config("permissions.roles.$role", []);
    }

    public static function isValid(string $role): bool
    {
        return in_array($role, self::ALL, true);
    }
}
