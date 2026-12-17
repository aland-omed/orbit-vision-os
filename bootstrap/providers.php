<?php

declare(strict_types=1);

use App\Modules\Ads\AdsServiceProvider;
use App\Modules\Approvals\ApprovalsServiceProvider;
use App\Modules\Artifacts\ArtifactsServiceProvider;
use App\Modules\Calendar\CalendarServiceProvider;
use App\Modules\ClientApprovals\ClientApprovalsServiceProvider;
use App\Modules\Clients\ClientsServiceProvider;
use App\Modules\Costs\CostsServiceProvider;
use App\Modules\Creative\CreativeServiceProvider;
use App\Modules\Director\DirectorServiceProvider;
use App\Modules\Evals\EvalsServiceProvider;
use App\Modules\Events\EventsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Integrations\IntegrationsServiceProvider;
use App\Modules\Knowledge\KnowledgeServiceProvider;
use App\Modules\Lessons\LessonsServiceProvider;
use App\Modules\Metrics\MetricsServiceProvider;
use App\Modules\Occasions\OccasionsServiceProvider;
use App\Modules\Policy\PolicyServiceProvider;
use App\Modules\Production\ProductionServiceProvider;
use App\Modules\Publishing\PublishingServiceProvider;
use App\Modules\Radar\RadarServiceProvider;
use App\Modules\Reports\ReportsServiceProvider;
use App\Modules\Research\ResearchServiceProvider;
use App\Modules\Roles\RolesServiceProvider;
use App\Modules\Shared\SharedServiceProvider;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\WorkflowsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    SharedServiceProvider::class,
    IdentityServiceProvider::class,
    ClientsServiceProvider::class,
    IntegrationsServiceProvider::class,
    PublishingServiceProvider::class,
    MetricsServiceProvider::class,
    AdsServiceProvider::class,
    ReportsServiceProvider::class,
    CalendarServiceProvider::class,
    ProductionServiceProvider::class,
    ClientApprovalsServiceProvider::class,
    WorkflowsServiceProvider::class,
    PolicyServiceProvider::class,
    EventsServiceProvider::class,
    CostsServiceProvider::class,
    CreativeServiceProvider::class,
    ApprovalsServiceProvider::class,
    DirectorServiceProvider::class,
    RolesServiceProvider::class,
    KnowledgeServiceProvider::class,
    ResearchServiceProvider::class,
    ArtifactsServiceProvider::class,
    TestingServiceProvider::class,
    OccasionsServiceProvider::class,
    RadarServiceProvider::class,
    LessonsServiceProvider::class,
    EvalsServiceProvider::class,
];
