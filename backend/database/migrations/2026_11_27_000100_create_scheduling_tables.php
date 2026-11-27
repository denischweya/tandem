<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ADR 0009 reopens the migration freeze for a named list of calendar, availability and event
// tables. This file creates the seven of them the scheduling sub-project reads and writes -
// manual_busy_blocks, sync_cursors, availability_searches, availability_suggestions,
// availability_responses, plan_events and event_participants - and nothing outside that list.
// The OAuth and provider-calendar tables on the same list belong to their own sub-projects.
//
// Every timestamp is timestamptz(6), for the reasons tests/Feature/Schema/ConstraintTest.php
// sweeps for. No string column carries a default: every writer names its value explicitly
// from the enum that owns it, so there is no default that could drift from an enum.
return new class extends Migration
{
    public function up(): void
    {
        // Busy intervals only - never a title, a location or an attendee. The mobile app reads
        // the device's calendars (EventKit / Android CalendarContract) and uploads start/end
        // pairs; nothing else about the underlying event reaches the server.
        Schema::create('manual_busy_blocks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // 'device' (uploaded from the phone's calendars) or 'manual' (typed by the user).
            // Only 'device' has a writer today; see App\Domain\Scheduling\BusySource.
            $table->string('source');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            // A tentative device event (EventKit's "tentative" availability) is a soft
            // constraint: the engine counts its owner as "maybe", not "busy".
            $table->boolean('tentative');
            $table->timestampsTz(6);

            $table->index(['user_id', 'starts_at']);
        });

        DB::statement('ALTER TABLE manual_busy_blocks ADD CONSTRAINT manual_busy_blocks_positive_length CHECK (ends_at > starts_at)');

        // The window a user's busy blocks are known to cover. Without it, "no busy blocks" is
        // ambiguous between "free all week" and "never synced", and the engine must not count a
        // member who never synced as free. One row per (user, source): each sync replaces it.
        Schema::create('sync_cursors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->timestampTz('window_start', 6);
            $table->timestampTz('window_end', 6);
            $table->timestampTz('synced_at', 6);
            $table->timestampsTz(6);

            $table->unique(['user_id', 'source']);
        });

        Schema::create('availability_searches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            // nullOnDelete: the search outlives its author's account, like plan_invites.invited_by.
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('timezone');
            // The resolved request: the local dates and time-of-day windows actually searched.
            $table->jsonb('parameters');
            // How many active members the search scored, and how many of them had synced data.
            $table->unsignedInteger('member_count');
            $table->unsignedInteger('members_with_data');
            $table->timestampsTz(6);

            // "The latest search for this Plan" is the read every suggestion route makes.
            $table->index(['plan_id', 'created_at']);
        });

        Schema::create('availability_suggestions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('search_id')->constrained('availability_searches')->cascadeOnDelete();
            // Denormalised from the search so the {suggestion} route parameter can be scoped to
            // the {plan} in one indexed predicate.
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('rank');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->unsignedSmallInteger('score');
            // Counts only. Which member is busy is never stored here, so it cannot leak.
            $table->unsignedInteger('free_count');
            $table->unsignedInteger('maybe_count');
            $table->unsignedInteger('busy_count');
            $table->unsignedInteger('unknown_count');
            $table->timestampsTz(6);

            $table->unique(['search_id', 'rank']);
            $table->index('plan_id');
        });

        DB::statement('ALTER TABLE availability_suggestions ADD CONSTRAINT availability_suggestions_positive_length CHECK (ends_at > starts_at)');

        Schema::create('availability_responses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('suggestion_id')->constrained('availability_suggestions')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // available | maybe | unavailable - App\Domain\Scheduling\SuggestionResponse.
            $table->string('response');
            $table->timestampsTz(6);

            $table->unique(['suggestion_id', 'user_id']);
            $table->index('user_id');
        });

        // Blueprint §11's field list, minus recurrence_rule and visibility (nothing in this
        // sub-project sets either), plus suggestion_id: the suggestion it was confirmed from.
        Schema::create('plan_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('suggestion_id')->nullable()->constrained('availability_suggestions')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('location')->nullable();
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->string('timezone');
            $table->boolean('all_day');
            // confirmed | cancelled - App\Domain\Scheduling\EventStatus.
            $table->string('status');
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->timestampsTz(6);

            // Blueprint §84's two plan_events indexes.
            $table->index(['plan_id', 'starts_at']);
            $table->index(['starts_at', 'ends_at']);
        });

        DB::statement('ALTER TABLE plan_events ADD CONSTRAINT plan_events_positive_length CHECK (ends_at > starts_at)');
        // At most one confirmed event per Plan. Re-confirming reschedules that row in place;
        // cancelling frees the slot for a later confirm. Enforced here, not only in the use case.
        DB::statement("CREATE UNIQUE INDEX plan_events_one_confirmed_per_plan ON plan_events (plan_id) WHERE status = 'confirmed'");

        Schema::create('event_participants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('plan_events')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // accepted | tentative | declined | pending - App\Domain\Scheduling\ParticipantStatus.
            $table->string('status');
            $table->timestampsTz(6);

            $table->unique(['event_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_participants');
        Schema::dropIfExists('plan_events');
        Schema::dropIfExists('availability_responses');
        Schema::dropIfExists('availability_suggestions');
        Schema::dropIfExists('availability_searches');
        Schema::dropIfExists('sync_cursors');
        Schema::dropIfExists('manual_busy_blocks');
    }
};
