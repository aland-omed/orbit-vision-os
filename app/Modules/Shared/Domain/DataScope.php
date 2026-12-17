<?php

declare(strict_types=1);

namespace App\Modules\Shared\Domain;

/**
 * Which client rows the current database session may see. Mirrors the `app.scope`
 * Postgres setting read by every row-level security policy.
 */
enum DataScope: string
{
    /** Nothing set: client-scoped tables return no rows. The default. */
    case None = '';

    /** One client: rows of `app.client_id`, plus agency-wide rows with a null client. */
    case Client = 'client';

    /** Read every client, write none. The Director's read tools. */
    case AllClientsRead = 'all';

    /** Read and write every client. Owner actions, seeders and system jobs. */
    case Owner = 'owner';
}
