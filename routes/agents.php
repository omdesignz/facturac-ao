<?php

use App\Fiscal\Agents\CompanyServer;
use App\Http\Controllers\AgentAuthorizationController;
use App\Http\Middleware\AuthorizeAgent;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

// These discovery, token and transport routes never start a browser session.
Route::controller(AgentAuthorizationController::class)->name('agents.oauth.')->group(function (): void {
    Route::get('/.well-known/oauth-protected-resource/mcp', 'resource')->name('resource');
    Route::get('/.well-known/oauth-protected-resource', 'resource')->name('root');
    Route::get('/.well-known/oauth-authorization-server', 'discovery')->name('discovery');
    Route::post('/oauth/register', 'register')->middleware('throttle:20,1,agent-registration')->name('register');
    Route::post('/oauth/token', 'token')->middleware('throttle:120,1,agent-exchange')->name('token');
});

Route::middleware(['throttle:600,1,agent-transport', AuthorizeAgent::class])->group(function (): void {
    Mcp::web('/mcp', CompanyServer::class)->withoutMiddleware(AddWwwAuthenticateHeader::class)->name('agents.transport');
});
