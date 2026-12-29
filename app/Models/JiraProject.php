<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Jira project with synced issues and who may browse it, as last synced from Jira.
 *
 * @property string $site Jira site URL without a trailing slash
 * @property string $key project prefix, e.g. ABC
 * @property string[] $account_ids Atlassian account IDs of the people with the Browse projects permission
 */
class JiraProject extends Model
{
    protected $fillable = ['site', 'key', 'account_ids'];

    protected function casts(): array
    {
        return ['account_ids' => 'array'];
    }
}
