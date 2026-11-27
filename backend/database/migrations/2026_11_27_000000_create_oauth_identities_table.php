<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADR 0009 reopens the migration freeze for a named list of tables, `oauth_identities` among
// them. Only that one table is created here: `oauth_consents` (provider tokens and scopes for
// calendar access) belongs to the calendar connect/sync sub-project, which has no consumer for
// it yet, and an unused table is a schema decision made before anyone could make it well.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // cascadeOnDelete covers the day-30 hard purge; DeleteAccount removes the rows
            // itself at soft-delete time, so a deleted account cannot be signed back into
            // through the provider during the grace window.
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            // The provider's stable account id: Google's and Apple's `sub` claim. Never the
            // email - both providers let the address change, and Apple's relay address can be
            // rotated by the user, while `sub` is permanent for one app.
            $table->string('subject');
            // The address the provider last asserted, kept for display on the linked-accounts
            // screen. Not used for lookup: identity lookup is by (provider, subject) only.
            $table->string('email')->nullable();
            $table->timestampTz('last_used_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['provider', 'subject']);
            // One identity per provider per user, which is what makes
            // DELETE /me/identities/{provider} unambiguous.
            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_identities');
    }
};
