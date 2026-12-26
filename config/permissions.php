<?php

use App\Auth\Permission;
use App\Auth\Role;

return [

    'roles' => [

        Role::DEVELOPER => [
            Permission::TICKETS_LIST,
            Permission::TICKETS_DEVELOP,
            Permission::TICKETS_SELF_REVIEW,
            Permission::TICKETS_COMMENT,
            Permission::PULL_REQUESTS_VIEW,
        ],

        Role::REVIEWER => [
            Permission::TICKETS_REVIEW,
            Permission::TICKETS_COMMENT,
            Permission::PULL_REQUESTS_LIST,
            Permission::PULL_REQUESTS_VIEW,
            Permission::PULL_REQUESTS_HISTORY,
            Permission::PULL_REQUESTS_APPROVE,
            Permission::COMMENTS_DRAFT,
            Permission::COMMENTS_PUBLISH,
            Permission::COMMENTS_MANAGE,
            Permission::COMMENTS_RESOLVE,
            Permission::AGENT_FILES_VIEW,
        ],

        Role::CODE_RULES_MANAGER => [
            Permission::PULL_REQUESTS_HISTORY,
            Permission::AGENT_FILES_VIEW,
            Permission::CODE_RULES_MANAGE,
        ],

        Role::REVIEW_RULES_MANAGER => [
            Permission::PULL_REQUESTS_HISTORY,
            Permission::AGENT_FILES_VIEW,
            Permission::REVIEW_RULES_MANAGE,
        ],

        Role::CONFIGURATION_MANAGER => [
            Permission::CONFIGURATION_VIEW,
            Permission::CONFIGURATION_UPDATE,
            Permission::USERS_MANAGE,
            Permission::ROLES_ASSIGN,
            Permission::NOTIFICATIONS_VIEW,
            Permission::NOTIFICATIONS_SEND,
        ],

    ],

];
