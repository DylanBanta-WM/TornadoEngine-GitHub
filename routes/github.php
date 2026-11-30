<?php

use App\Http\Middleware\AuthenticateHarness;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use TornadoEngine\Broker\Http\OnlyFromHarness;
use TornadoEngine\GitHub\Http\GitHubController;
use TornadoEngine\GitHub\Mcp\GitHubServer;

// Chat's publish_module tool, for the harness only.
Mcp::web('/mcp/github', GitHubServer::class)->middleware([OnlyFromHarness::class, AuthenticateHarness::class]);

// The district's account (Administration → GitHub) and each person's own (Profile): the same steps, kept apart.
$account = fn (string $for) => function () use ($for) {
    Route::post('/connect', [GitHubController::class, 'connect'])->name('connect')->defaults('for', $for);
    Route::post('/connect/check', [GitHubController::class, 'check'])->name('check')->defaults('for', $for);
    Route::post('/connected', [GitHubController::class, 'connected'])->name('connected')->defaults('for', $for);
    Route::post('/disconnect', [GitHubController::class, 'disconnect'])->name('disconnect')->defaults('for', $for);
};

Route::middleware(['web', 'auth', 'can:administration'])->prefix('administration/github')->name('github.')->group(function () use ($account) {
    Route::post('/', [GitHubController::class, 'save'])->name('save');
    $account('district')();
});

Route::middleware(['web', 'auth', 'can:github.publish'])->prefix('profile/github')->name('github.me.')->group($account('me'));

Route::middleware(['web', 'auth', 'can:github.publish'])->post('/modules/publish', [GitHubController::class, 'publish'])->name('github.publish');
Route::middleware(['web', 'auth', 'can:github.publish'])->post('/modules/work-on', [GitHubController::class, 'workOn'])->name('github.work-on');
