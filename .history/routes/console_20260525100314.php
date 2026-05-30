<?php

use Illuminate\Support\Facades\Schedule;
use App\Jobs\ProcessAutoSavings;      // ADD THIS
use App\Jobs\GenerateMonthlyInsights; // ADD THIS
use App\Models\User;

// -----------------------------------------------
// AUTO SAVINGS SCHEDULER
// -----------------------------------------------

// Run daily auto-saves every day at 8:00 AM Lagos time
Schedule::job(new ProcessAutoSavings('daily'))
    ->dailyAt('08:00')
    ->timezone('Africa/Lagos')
    ->name('auto-savings-daily')
    ->withoutOverlapping();

// Run weekly auto-saves every Monday at 8:00 AM
Schedule::job(new ProcessAutoSavings('weekly'))
    ->weeklyOn(1, '08:00')
    ->timezone('Africa/Lagos')
    ->name('auto-savings-weekly')
    ->withoutOverlapping();

// Run monthly auto-saves on the 1st of every month
Schedule::job(new ProcessAutoSavings('monthly'))
    ->monthlyOn(1, '08:00')
    ->timezone('Africa/Lagos')
    ->name('auto-savings-monthly')
    ->withoutOverlapping();

// -----------------------------------------------
// BUDGET RESET SCHEDULER
// -----------------------------------------------

// Reset expired budgets daily at midnight
Schedule::command('budgets:reset')
    ->dailyAt('00:01')
    ->timezone('Africa/Lagos')
    ->name('budgets-reset')
    ->withoutOverlapping();

// -----------------------------------------------
// INSIGHTS GENERATOR
// -----------------------------------------------

// Generate insights for all users on the 1st of every month
Schedule::command('insights:generate')
    ->monthlyOn(1, '02:00')
    ->timezone('Africa/Lagos')
    ->name('insights-generate-monthly')
    ->withoutOverlapping();