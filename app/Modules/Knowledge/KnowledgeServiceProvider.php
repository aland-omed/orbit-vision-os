<?php

declare(strict_types=1);

namespace App\Modules\Knowledge;

use App\Modules\Knowledge\Console\EmbedKnowledgeCommand;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Knowledge\Http\ClientMemoryController;
use App\Modules\Knowledge\Http\InternalKnowledgeController;
use App\Modules\Knowledge\Http\InternalOnboardingController;
use App\Modules\Knowledge\Http\KnowledgeEngineController;
use App\Modules\Knowledge\Http\OnboardingController;
use App\Modules\Knowledge\Infrastructure\Embeddings\NotConfiguredEmbeddingProvider;
use App\Modules\Knowledge\Infrastructure\Embeddings\OpenAiEmbeddingProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Knowledge search and the occasion registry (p1.roles_v0; the full knowledge engine is Phase 2). */
final class KnowledgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The OpenAI adapter exists only with a key and the explicit billing opt-in; otherwise nothing is ever sent.
        $this->app->bind(EmbeddingProvider::class, function (): EmbeddingProvider {
            $key = config('orbit.knowledge.openai_api_key');
            $model = (string) config('orbit.knowledge.embedding_model', 'text-embedding-3-small');
            if (! is_string($key) || $key === '') {
                return new NotConfiguredEmbeddingProvider('OPENAI_API_KEY is not configured.', $model);
            }
            if (config('orbit.billing.providers.openai') !== true) {
                return new NotConfiguredEmbeddingProvider('OpenAI billing is not enabled (ORBIT_BILLABLE_OPENAI_ENABLED).', $model);
            }

            return new OpenAiEmbeddingProvider($key, $model);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([EmbedKnowledgeCommand::class]);
        }
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->group(function (): void {
            Route::get('memory', [ClientMemoryController::class, 'show'])->whereUuid('client');
            Route::post('facts', [ClientMemoryController::class, 'fact'])->whereUuid('client');
            Route::post('facts/{fact}/approve', [ClientMemoryController::class, 'approveFact'])->whereUuid(['client', 'fact']);
            Route::post('assets', [ClientMemoryController::class, 'asset'])->whereUuid('client');
            Route::post('assets/{asset}/approve', [ClientMemoryController::class, 'approveAsset'])->whereUuid(['client', 'asset']);
            Route::get('assets/{asset}/file', [ClientMemoryController::class, 'file'])->whereUuid(['client', 'asset']);
            Route::post('documents', [KnowledgeEngineController::class, 'document'])->whereUuid('client');
            Route::post('documents/{document}/extract', [KnowledgeEngineController::class, 'extract'])->whereUuid(['client', 'document']);
            Route::post('documents/{document}/text', [KnowledgeEngineController::class, 'text'])->whereUuid(['client', 'document']);
            Route::post('glossary', [KnowledgeEngineController::class, 'glossary'])->whereUuid('client');
            Route::patch('glossary/{glossary}', [KnowledgeEngineController::class, 'updateGlossary'])->whereUuid(['client', 'glossary']);
            Route::post('glossary/{glossary}/archive', [KnowledgeEngineController::class, 'archiveGlossary'])->whereUuid(['client', 'glossary']);
            Route::post('lessons', [KnowledgeEngineController::class, 'lesson'])->whereUuid('client');
            Route::patch('lessons/{lesson}', [KnowledgeEngineController::class, 'updateLesson'])->whereUuid(['client', 'lesson']);
            Route::post('lessons/{lesson}/approve', [KnowledgeEngineController::class, 'approveLesson'])->whereUuid(['client', 'lesson']);
            Route::post('lessons/{lesson}/archive', [KnowledgeEngineController::class, 'archiveLesson'])->whereUuid(['client', 'lesson']);
            Route::post('brand-kits', [ClientMemoryController::class, 'kit'])->whereUuid('client');
            Route::post('brand-kits/{kit}/approve', [ClientMemoryController::class, 'approveKit'])->whereUuid(['client', 'kit']);
            Route::post('brand-kits/{kit}/reject', [OnboardingController::class, 'rejectKit'])->whereUuid(['client', 'kit']);
            Route::post('facts/decisions', [OnboardingController::class, 'decideFacts'])->whereUuid('client');
            Route::post('onboarding', [OnboardingController::class, 'start'])->whereUuid('client');
        });
        Route::middleware(['api', 'capability:knowledge:read'])->prefix('internal/v1')->group(function (): void {
            Route::post('knowledge/search', [InternalKnowledgeController::class, 'search']);
            Route::get('documents', [InternalOnboardingController::class, 'documents']);
            Route::get('documents/{document}', [InternalOnboardingController::class, 'document'])->whereUuid('document');
        });
        Route::middleware(['api', 'capability:knowledge:propose'])->prefix('internal/v1')->group(function (): void {
            Route::post('knowledge/facts/propose', [InternalOnboardingController::class, 'proposeFact']);
            Route::post('knowledge/brand-kits/propose', [InternalOnboardingController::class, 'proposeBrandKit']);
        });
    }
}
