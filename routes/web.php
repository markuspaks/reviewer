<?php

use App\Auth\Permission;
use App\Http\Controllers\AgentFileController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\DevelopController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\McpTokenController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PullRequestReviewController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\RequireBitbucketToken;
use App\Http\Middleware\RequireWorkspaceAccess;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:login');
});

Route::middleware('auth')->group(function () {
    Route::post('logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', [ReviewController::class, 'index'])->name('reviews.index');
    Route::get('develop', [DevelopController::class, 'index'])->name('develop.index')->can(Permission::TICKETS_LIST);
    Route::get('/notifications', [NotificationController::class, 'index'])->can(Permission::NOTIFICATIONS_VIEW);
    Route::post('/notifications/emails', [NotificationController::class, 'sendEmails'])->can(Permission::NOTIFICATIONS_SEND);

    Route::get('configuration', [ConfigurationController::class, 'index']);
    Route::put('configuration', [ConfigurationController::class, 'update'])->can(Permission::CONFIGURATION_UPDATE);
    Route::put('configuration/users', [UserController::class, 'update'])->can(Permission::USERS_MANAGE);
    Route::post('configuration/mcp-token', [McpTokenController::class, 'store'])->can(Permission::MCP_CONNECT);
    Route::delete('configuration/mcp-token', [McpTokenController::class, 'destroy'])->can(Permission::MCP_CONNECT);
    Route::post('configuration/bitbucket-token', [AccountController::class, 'storeBitbucketToken'])->can(Permission::BITBUCKET_TOKEN);
    Route::delete('configuration/bitbucket-token', [AccountController::class, 'destroyBitbucketToken'])->can(Permission::BITBUCKET_TOKEN);
    Route::put('configuration/password', [AccountController::class, 'updatePassword']);

    Route::get('files', [AgentFileController::class, 'index'])->can(Permission::AGENT_FILES_VIEW);
    Route::post('files', [AgentFileController::class, 'store'])->can(Permission::AGENT_FILES_VIEW);
    Route::put('files/{file}', [AgentFileController::class, 'update'])->can(Permission::AGENT_FILES_VIEW);
    Route::delete('files/{file}', [AgentFileController::class, 'destroy'])->can(Permission::AGENT_FILES_VIEW);

    Route::prefix('pull-requests/{workspace}/{repository}/{id}')
        ->middleware(['can:' . Permission::PULL_REQUESTS_VIEW, RequireWorkspaceAccess::class, RequireBitbucketToken::class])
        ->where(['workspace' => '[A-Za-z0-9_.-]+', 'repository' => '[A-Za-z0-9_.-]+', 'id' => '[0-9]+', 'comment' => '[0-9]+', 'draft' => '[0-9]+'])
        ->controller(PullRequestReviewController::class)
        ->group(function () {
            Route::get('/', 'show')->name('pull-requests.review');
            Route::put('viewed', 'markViewed')->name('pull-requests.viewed');
            Route::get('file', 'fileContent')->name('pull-requests.file');
            Route::post('drafts', 'storeDraft')->name('pull-requests.drafts.store')->can(Permission::COMMENTS_DRAFT);
            Route::put('drafts/{draft}', 'updateDraft')->name('pull-requests.drafts.update')->can(Permission::COMMENTS_DRAFT);
            Route::delete('drafts/{draft}', 'destroyDraft')->name('pull-requests.drafts.destroy')->can(Permission::COMMENTS_DRAFT);
            Route::post('drafts/publish', 'publish')->name('pull-requests.drafts.publish')->can(Permission::COMMENTS_PUBLISH);
            Route::put('review-state', 'setReviewState')->name('pull-requests.review-state')->can(Permission::PULL_REQUESTS_APPROVE);
            Route::put('comments/{comment}', 'update')->name('pull-requests.comments.update')->can(Permission::COMMENTS_MANAGE);
            Route::delete('comments/{comment}', 'destroy')->name('pull-requests.comments.destroy')->can(Permission::COMMENTS_MANAGE);
            Route::put('comments/{comment}/resolution', 'setResolved')->name('pull-requests.comments.resolution')->can(Permission::COMMENTS_RESOLVE);
        });
});
