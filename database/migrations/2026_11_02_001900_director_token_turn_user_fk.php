<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security review L5: a Director turn token's user must be its turn's user. A composite unique key
 * on director_turns and a composite foreign key from capability_tokens enforce it in the database.
 * Additive: one constraint each, existing rows already satisfy them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table director_turns add constraint director_turns_id_user_unique unique (id, user_id)');
        DB::statement('alter table capability_tokens add constraint capability_tokens_turn_user_fk foreign key (director_turn_id, user_id) references director_turns (id, user_id)');
    }

    public function down(): void
    {
        DB::statement('alter table capability_tokens drop constraint if exists capability_tokens_turn_user_fk');
        DB::statement('alter table director_turns drop constraint if exists director_turns_id_user_unique');
    }
};
