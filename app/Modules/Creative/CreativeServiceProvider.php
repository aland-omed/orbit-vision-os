<?php

declare(strict_types=1);

namespace App\Modules\Creative;

use App\Modules\Creative\Application\Qa\GraphicQaGate;
use App\Modules\Creative\Console\SyncTemplatesCommand;
use App\Modules\Creative\Http\ArchiveController;
use App\Modules\Creative\Http\CreativeController;
use App\Modules\Creative\Http\GraphicsController;
use App\Modules\Creative\Http\InternalImageController;
use App\Modules\Creative\Http\InternalOriginalityController;
use App\Modules\Creative\Http\InternalQaController;
use App\Modules\Creative\Http\InternalRenderController;
use App\Modules\Creative\Http\QaStudioController;
use App\Modules\Creative\Http\StudioViewsController;
use App\Modules\Creative\Http\TemplateController;
use App\Modules\Creative\Http\TemplateTaskController;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CreativeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PreApprovalCheck::class, GraphicQaGate::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncTemplatesCommand::class]);
        }
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('templates', [TemplateController::class, 'index']);
            Route::get('templates/{template}', [TemplateController::class, 'show'])->whereUuid('template');
            Route::get('template-versions/{version}/fixtures/{locale}/{size}/image', [TemplateController::class, 'image'])
                ->whereUuid('version')->where('locale', 'ckb|ar|en')->where('size', '[0-9]{2,4}x[0-9]{2,4}');
        });
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/template-tasks')->group(function (): void {
            Route::get('', [TemplateTaskController::class, 'index']);
            Route::post('', [TemplateTaskController::class, 'store'])->middleware('throttle:20,1');
            Route::get('{task}', [TemplateTaskController::class, 'show'])->whereUuid('task');
            Route::post('{task}/merge', [TemplateTaskController::class, 'merge'])->whereUuid('task')->middleware('throttle:20,1');
            Route::post('{task}/confirm', [TemplateTaskController::class, 'confirm'])->whereUuid('task')->middleware('throttle:20,1');
            Route::post('{task}/reject', [TemplateTaskController::class, 'reject'])->whereUuid('task')->middleware('throttle:20,1');
            Route::get('{task}/fixtures/{side}/{locale}/{size}/image', [TemplateTaskController::class, 'image'])
                ->whereUuid('task')->where('side', 'before|after')->where('locale', 'ckb|ar|en')->where('size', '[0-9]{2,4}x[0-9]{2,4}');
        });
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}/creative')->group(function (): void {
            Route::get('', [CreativeController::class, 'index'])->whereUuid('client');
            Route::post('', [CreativeController::class, 'prepare'])->whereUuid('client')->middleware('throttle:20,1');
            Route::get('{handoff}/brief', [CreativeController::class, 'brief'])->whereUuid(['client', 'handoff']);
            Route::get('{handoff}/references/{index}', [CreativeController::class, 'reference'])->whereUuid(['client', 'handoff'])->whereNumber('index');
            Route::post('{handoff}/outputs', [CreativeController::class, 'import'])->whereUuid(['client', 'handoff'])->middleware('throttle:20,1');
            Route::get('{handoff}/outputs/{version}', [CreativeController::class, 'output'])->whereUuid(['client', 'handoff'])->whereNumber('version');
        });
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/studio')->group(function (): void {
            Route::get('strategies', [StudioViewsController::class, 'strategies']);
            Route::get('concepts', [StudioViewsController::class, 'concepts']);
            Route::get('script-packages', [StudioViewsController::class, 'scriptPackages']);
            Route::get('graphics', [GraphicsController::class, 'index']);
            Route::get('qa', [QaStudioController::class, 'index']);
            Route::get('archive', [ArchiveController::class, 'index']);
            Route::get('assets/{asset}/history', [ArchiveController::class, 'history'])->whereUuid('asset');
            Route::get('assets/{asset}/image', [GraphicsController::class, 'assetImage'])->whereUuid('asset');
        });
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/export-sets')->group(function (): void {
            Route::post('', [GraphicsController::class, 'createExport'])->middleware('throttle:20,1');
            Route::get('{set}', [GraphicsController::class, 'showExport'])->whereUuid('set');
            Route::get('{set}/items/{index}', [GraphicsController::class, 'item'])->whereUuid('set')->whereNumber('index');
            Route::get('{set}/zip', [GraphicsController::class, 'zip'])->whereUuid('set');
        });
        Route::middleware(['api', 'capability:knowledge:read'])->prefix('internal/v1')->group(function (): void {
            Route::post('originality/check', [InternalOriginalityController::class, 'check']);
        });
        Route::middleware(['api', 'capability:qa:run'])->prefix('internal/v1')->group(function (): void {
            Route::post('qa/checks', [InternalQaController::class, 'checks']);
            Route::get('qa/view', [InternalQaController::class, 'view']);
            Route::post('qa/reviews', [InternalQaController::class, 'review']);
        });
        Route::middleware(['api', 'capability:template:request'])->prefix('internal/v1')->group(function (): void {
            Route::post('templates/tasks', [InternalQaController::class, 'templateTask'])->middleware('throttle:20,1');
        });
        Route::middleware(['api', 'capability:render:use'])->prefix('internal/v1')->group(function (): void {
            Route::post('render/compose', [InternalRenderController::class, 'compose']);
            Route::post('render/preview', [InternalRenderController::class, 'preview']);
        });
        // The render service has no token: a short-lived signed URL (path and query, any host) is the capability.
        Route::middleware(['api', 'throttle:120,1', 'signed:relative'])->prefix('internal/v1')->group(function (): void {
            Route::get('render/assets/{asset}', [InternalRenderController::class, 'asset'])->whereUuid('asset')->name('internal.render.asset');
        });
        Route::middleware(['api', 'capability:image:generate'])->prefix('internal/v1')->group(function (): void {
            Route::post('images/authorize', [InternalImageController::class, 'authorizeCall']);
            Route::post('images/record', [InternalImageController::class, 'record']);
            Route::post('images/release', [InternalImageController::class, 'release']);
            Route::get('images/references/{asset}', [InternalImageController::class, 'reference'])->whereUuid('asset')
                ->middleware('signed:relative')->name('internal.images.reference');
        });
    }
}
