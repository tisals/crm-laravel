<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The engine of the cold campaigns: every minute it checks what the rate
// of the account allows and queues that many emails. The daily cap is a
// RATE, not a batch: the 900 of the day leave spread over the working
// window (one every ~32 seconds), instead of all at once at the beginning
// of the morning.
// The mutex has a SHORT life on purpose: without an expiry, a command
// that fails leaves the lock taken for a whole day and the engine goes
// silent. Five minutes is plenty (the command takes seconds), and if it
// fails the next minute tries again.
Schedule::command('crm:frio-enviar')
    ->everyMinute()
    ->timezone('America/Bogota')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->runInBackground();

// The groups of the campaigns: the audience is split into cohorts that
// enter the sequence together (each step is relative to the group's start:
// day 0, 2, 5, 7, 9). Two groups work in parallel and, when they finish
// their rhythm, the next pair starts.
//
// It has to run ON ITS OWN: a subscriber without a group does not know
// when its next step comes, so the sequence would stop after the first
// email. It only does the heavy work when a slot is free (the rest of the
// time it returns in one query).
Schedule::command('crm:frio-planificar')
    ->hourly()
    ->timezone('America/Bogota')
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground();

// Refresh the dashboard KPI snapshot nightly at 3am (off-peak).
// Reads serve from a single SELECT instead of 70+ aggregations → sub-50ms
// dashboard load. Manual trigger: `php artisan crm:refresh-dashboard-snapshot`.
Schedule::command('crm:refresh-dashboard-snapshot')
    ->dailyAt('03:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Refresh the user_identity_snapshot (CQRS-Lite read model for /me/identity).
// The /me/identity endpoint serves from a single row instead of joining
// 6 tables on every request → sub-80ms p95 cache-hit. Manual trigger:
// `php artisan crm:refresh-user-identity-snapshot --user=ID`.
Schedule::command('crm:refresh-user-identity-snapshot')
    ->dailyAt('03:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Process the webhook outbox every 30 seconds (janus-apps-canonicalization T4.3).
// Dispatches pending events to mercurio with exponential backoff on failure.
Schedule::command('app:process-webhook-outbox')
    ->everyThirtySeconds()
    ->withoutOverlapping();

// Digest semanal de operacion (odd/tasks/digest-semanal-operacion.md).
// Un solo documento semanal: cada bloque declara su fuente y su fecha de
// corte, para que un numero distinto al esperado sea explicable por el dato
// y no se convierta en discusion interpersonal.
// Manual: `php artisan digest:semanal --stdout`.
Schedule::command('digest:semanal')
    ->weeklyOn(1, '07:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping()
    ->onOneServer();
