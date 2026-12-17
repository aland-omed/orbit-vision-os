<?php

declare(strict_types=1);

namespace App\Modules\Clients;

use App\Modules\Clients\Http\ClientController;
use App\Modules\Clients\Http\ClientPolicy;
use App\Modules\Clients\Http\ClientWorkController;
use App\Modules\Clients\Http\ContractController;
use App\Modules\Clients\Http\InternalClientController;
use App\Modules\Clients\Infrastructure\Client;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ClientsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Client::class, ClientPolicy::class);

        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::post('clients', [ClientController::class, 'store']);
            Route::patch('clients/{client}', [ClientController::class, 'update'])->whereUuid('client');
            Route::get('clients', [ClientController::class, 'index']);
            Route::get('clients/{client}', [ClientController::class, 'show'])->whereUuid('client');
            Route::prefix('clients/{client}')->whereUuid('client')->group(function (): void {
                Route::get('work', [ClientWorkController::class, 'work']);
                Route::get('archive', [ClientWorkController::class, 'archive']);
                Route::get('contacts', [ContractController::class, 'contacts']);
                Route::post('contacts', [ContractController::class, 'storeContact']);
                Route::patch('contacts/{contact}', [ContractController::class, 'updateContact'])->whereUuid('contact');
                Route::get('contracts', [ContractController::class, 'contracts']);
                Route::post('contracts', [ContractController::class, 'storeContract']);
                Route::patch('contracts/{contract}', [ContractController::class, 'updateContract'])->whereUuid('contract');
                Route::post('contracts/{contract}/deliverables', [ContractController::class, 'storeDeliverable'])->whereUuid('contract');
                Route::patch('contracts/{contract}/deliverables/{deliverable}', [ContractController::class, 'updateDeliverable'])->whereUuid(['contract', 'deliverable']);
                Route::get('contracts/{contract}/ledger', [ContractController::class, 'entries'])->whereUuid('contract');
                Route::post('contracts/{contract}/ledger', [ContractController::class, 'storeEntry'])->whereUuid('contract');
                Route::get('contracts/{contract}/rollup', [ContractController::class, 'rollup'])->whereUuid('contract');
            });
        });

        Route::middleware(['api', 'capability:graph:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('clients', [InternalClientController::class, 'index']);
            Route::get('clients/{client}', [InternalClientController::class, 'show'])->whereUuid('client');
        });
    }
}
