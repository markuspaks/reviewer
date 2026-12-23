<?php

use App\Console\Commands\SendEmails;
use App\Console\Commands\SyncData;
use App\Http\Middleware\RequireBitbucketToken;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule) {
        $schedule
            ->command(SyncData::class)
            ->everyFiveMinutes()
            ->withoutOverlapping(30);

        $schedule
            ->command(SendEmails::class)
            ->dailyAt('08:00')
            ->weekdays();
    })
    ->withMiddleware(function (Middleware $middleware) {
        // Permissions (can:...) are checked before the review pages ask for a Bitbucket token, so a user without the
        // permission gets 403, not a redirect to add a token.
        $middleware->appendToPriorityList(Authorize::class, RequireBitbucketToken::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
    })->create();
