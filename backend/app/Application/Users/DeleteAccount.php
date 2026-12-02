<?php

declare(strict_types=1);

namespace App\Application\Users;

use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Domain\Plans\PlanStatus;
use App\Domain\Shared\Clock;
use App\Infrastructure\Auth\AccessTokenRevoker;
use App\Infrastructure\Auth\OAuth\RevokeAppleRefreshToken;
use App\Infrastructure\Outbox\OutboxWriter;
use App\Infrastructure\Users\AvatarStorage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\ManualBusyBlock;
use App\Models\OAuthIdentity;
use App\Models\Plan;
use App\Models\PlanActivity;
use App\Models\PlanInvite;
use App\Models\PlanMember;
use App\Models\PlanMessage;
use App\Models\SyncCursor;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Spec §9.3 steps 1-5, in one transaction with the outbox event. Cycle 1's procedure is
 * narrower than full §127 because there are no calendar connections or provider tokens yet;
 * the calendar cycle adds the revocation steps where those connections first exist. Linked
 * OAuth identities (ADR 0008) are deleted with the account's devices.
 *
 * Plus the two clauses the Wave 2 design document's §14.1 adds to spec §9.3 (recorded in its
 * §19 amendment table): the departing user's outstanding invites are revoked, and the `email`
 * of unaccepted invites addressed to them is nulled. Wave 1a Task 8 resolved `plan_invites`
 * as out of scope here and answered only half of it - the schema handles the historical trail
 * at hard-delete time, through `invited_by`/`accepted_by`'s `nullOnDelete`, which says nothing
 * about whether a LIVE credential issued by a deleted account keeps working. It does not, as
 * of §14.1: an invite is an exercise of the inviter's authority over a Plan, and the 14-day
 * TTL is a product convenience rather than a security bound.
 */
final readonly class DeleteAccount
{
    public function __construct(
        private Clock $clock,
        private AccessTokenRevoker $accessTokens,
        private OutboxWriter $outbox,
        private AvatarStorage $avatars,
    ) {}

    /**
     * Everything below is inside one transaction, including the outbox write, and that is
     * the load-bearing part rather than a tidy-up: a failure after step 1 but before step 5
     * would leave an account whose sessions are all revoked and whose row is still live -
     * someone locked out of an account they did not finish deleting, which is the worst
     * outcome available here.
     *
     * Note that the rollback is wanted here, which is the opposite of
     * RefreshSession::execute(), where a throw inside the transaction wrongly undid a chain
     * revocation that had to persist (see that method's docblock). The difference is that
     * nothing here is a security action that must survive the failure of a later one -
     * revoking the sessions is only correct if the account really is being deleted.
     */
    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $now = $this->clock->now();

            // Step 4. Nothing in this method writes plan_activity, so no ordering against
            // the two ownership branches is at stake today - it is first only so that it
            // stays first if a later cycle makes an ownership transfer write an activity row,
            // which must not then be anonymised by this same call.
            PlanActivity::query()->where('actor_id', $user->id)->update(['actor_id' => null]);

            // Step 4's other half (ADR 0012). The chat design document §3 argues
            // plan_messages.user_id from the line above - a conversation that loses messages as
            // people leave is the same defect as a feed that does - and this statement is what
            // that argument asks for. It was impossible to write until ADR 0012 made the column
            // nullable, which is why it is new rather than original.
            //
            // The column's own ON DELETE SET NULL does not make this redundant, for the reason
            // the comment on step 5 below already gives about plans.owner_id's RESTRICT: step 5
            // is a SOFT delete, so no foreign key fires here at all. Without this statement the
            // author reference survives the deletion in full and is only cleared 30 days later
            // by PurgeDeletedUsersCommand - which is precisely the window §9.3 exists to close.
            PlanMessage::query()->where('user_id', $user->id)->update(['user_id' => null]);

            // Steps 3 (Groups, deleted rather than transferred - see deleteOwnedGroups()) and 2,
            // in that order, and the order between THESE TWO IS IMMATERIAL -
            // recorded because an earlier version of this comment claimed otherwise and would
            // have had someone preserve a dependency that does not exist. Deleting a Group
            // does set plans.group_id to NULL (SET NULL in the migration), but
            // resolvePlanOwnership() loads its Plans with a fresh query that runs after this
            // line, so those rows already carry whatever the SET NULL left - and it never
            // reads group_id in any case, writing only owner_id, status and archived_at
            // through forceFill()->save(), which sends dirty attributes only.
            //
            // What IS load-bearing is that both run before step 5: plans.owner_id and
            // groups.owner_id are NOT NULL with RESTRICT, and step 5's soft delete is what
            // keeps that RESTRICT from ever being asked here - the day-30 hard delete is
            // where it finally is.
            $this->deleteOwnedGroups($user);
            $this->resolvePlanOwnership($user, $now);

            // The role is demoted along with the status, in the one update that was already
            // running. Without it a transferred Plan carries two rows claiming
            // role = 'owner' - the departing one, now `left`, and the successor promoted
            // just above - which is schema-legal, since the only unique key here is
            // (plan_id, user_id), and wrong for any reader that answers "who owns this Plan"
            // from plan_members.role rather than from plans.owner_id.
            PlanMember::query()
                ->where('user_id', $user->id)
                ->update([
                    'status' => MemberStatus::Left->value,
                    'role' => MemberRole::Member->value,
                ]);

            // §14.1 clause 1. Every invite this user sent that nobody has accepted and nobody
            // has revoked. Without it, a live credential issued by an account that no longer
            // exists stays acceptable for the rest of PlanInviteTokens::TTL_DAYS (14) - and the
            // Plan it opens may be one resolvePlanOwnership() handed to an admin six lines
            // above, who never approved that invite. The one person who could have revoked it no
            // longer exists.
            //
            // NOT plan-scoped, deliberately: an invite this user sent as an admin on somebody
            // else's Plan is still this user's exercise of authority.
            //
            // `revoked_at IS NULL` as well as `accepted_at IS NULL`: without it, an invite
            // revoked three weeks ago is re-stamped with this instant, which rewrites the trail
            // that this table's nullOnDelete choices exist to protect. An accepted invite is
            // exempt because somebody joined through it - there is no live credential left to
            // end, and the row is the membership history blueprint §127 step 6 preserves.
            //
            // No plan_activity row for either clause. Step 4 above has already nulled actor_id
            // for this user, so a row written here with actor_id = $user->id would escape the
            // anonymisation this same transaction just performed, and a row written before step
            // 4 would be anonymised into "someone revoked an invite". The user.deleted outbox
            // event below is the record of the deletion.
            PlanInvite::query()
                ->where('invited_by', $user->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

            // §14.1 clause 2. Blueprint §127 step 3 requires removing personal information, and
            // an unaccepted invite row carrying a deleted user's address is exactly that, with no
            // trail value because nobody joined through it. An ACCEPTED invite keeps its address:
            // accepted_by makes it part of the Plan's membership history, which blueprint §127
            // step 6 preserves, and which is what both resource layers argue
            // PlanInviteView::$invitedByName's nullability from.
            //
            // Legal rather than a 23514: plan_invites' lowercase constraint is NULL-tolerant by
            // construction - CHECK (email IS NULL OR email = lower(email)), measured in
            // 2026_10_06_000200_create_plan_tables.php - so NULL is a value it admits.
            //
            // The equality needs no lower() on either side, and adding one would be worse than
            // noise: users.email carries CHECK (email = lower(email)) and plan_invites.email
            // carries the NULL-tolerant form of the same rule, so both are lowercase at the
            // database level, and a case-insensitive comparison here would hide a constraint
            // violation that cannot occur.
            //
            // No `revoked_at IS NULL` here, unlike clause 1: an invite that was revoked and never
            // accepted still carries the address, and revocation is not erasure. Read $user->email
            // before step 5 purely for readability - the soft delete below leaves the attribute
            // in memory, so this is not a dependency.
            PlanInvite::query()
                ->where('email', $user->email)
                ->whereNull('accepted_at')
                ->update(['email' => null]);

            // Step 1. Every refresh token and every Sanctum access token the account holds.
            // revokeAllFor() rather than a third copy of $user->tokens()->delete(), simply so
            // that "delete every access token this user holds" has one implementation - the
            // same one RefreshSession's replay branch and ResetPassword call. The soft-delete
            // reasoning in AccessTokenRevoker's docblock is about ITS other callers, not this
            // one: step 5 has not run yet here, so $user is still a live row.
            $user->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => $now]);
            $this->accessTokens->revokeAllFor($user->id);
            $user->devices()->delete();

            // Busy blocks and their sync window describe the user's private calendar, so they go
            // now rather than waiting for the day-30 purge's cascade.
            ManualBusyBlock::query()->where('user_id', $user->id)->delete();
            SyncCursor::query()->where('user_id', $user->id)->delete();

            // Removed now, not left to the day-30 purge's cascade: a soft-deleted account must
            // not be reachable through Google or Apple during its grace window, and a later
            // sign-in with the same provider account must not find a link to it.
            //
            // Apple identities holding a refresh token also get the user's Apple authorization
            // revoked (App Store Review Guideline 5.1.1(v)), queued after commit so a deletion
            // never waits on Apple or fails because of it; the job retries and logs.
            $user->oauthIdentities()
                ->whereNotNull('provider_refresh_token')
                ->get()
                ->each(fn (OAuthIdentity $identity) => RevokeAppleRefreshToken::dispatchFor($identity, 'account_deleted'));
            $user->oauthIdentities()->delete();

            // The profile photo is a picture of the person, so it goes now rather than at the
            // day-30 purge - and the purge's cascade would only ever remove the row, never the
            // file. The row is cleared inside the transaction; the file is deleted only once
            // the transaction has committed, so a rolled-back deletion (see above) leaves a
            // profile that still points at a file that still exists.
            $avatarPath = $user->profile->avatar_path;

            if ($avatarPath !== null) {
                $user->profile()->update(['avatar_path' => null]);
                DB::afterCommit(fn () => $this->avatars->delete($avatarPath));
            }

            // Step 5. A soft delete: users.deleted_at exists so the day-30 purge
            // (App\Console\Commands\PurgeDeletedUsersCommand) has something to find, and so
            // plans.owner_id's RESTRICT is never asked to fire here.
            $user->delete();

            $this->outbox->write('User', $user->id, 'user.deleted', [
                'user_id' => $user->id,
                'soft_deleted_at' => $now->format(DATE_RFC3339_EXTENDED),
            ]);
        });
    }

    /**
     * Step 3, superseding spec §9.3's "transfer to the longest-standing member" for Groups
     * (backend/docs/people-groups-api.md). A Group is private to its owner - nobody else can
     * see that it exists, its name, or who is in it - so handing it to a member would disclose
     * exactly that to someone the owner never shared it with. Every Group this user owns is
     * deleted instead, whoever else is in it. Nothing anyone else can see is lost: Plans made
     * from a Group keep their members and only lose plans.group_id (SET NULL).
     *
     * group_members rows are deleted explicitly rather than left to the FK's cascade, because
     * the cascade only fires on a HARD delete of the parent and stating it here keeps the
     * method correct if Group ever gains SoftDeletes. Then the user's own memberships in other
     * owners' Groups go too - those Groups belong to someone else and survive.
     *
     * Also what keeps the day-30 purge quiet: groups.owner_id is NOT NULL with RESTRICT, and
     * after this no Group can point at a soft-deleted user.
     */
    private function deleteOwnedGroups(User $user): void
    {
        $owned = Group::query()->where('owner_id', $user->id)->pluck('id')->all();

        if ($owned !== []) {
            GroupMember::query()->whereIn('group_id', $owned)->delete();
            Group::query()->whereIn('id', $owned)->delete();
        }

        GroupMember::query()->where('user_id', $user->id)->delete();
    }

    private function resolvePlanOwnership(User $user, DateTimeImmutable $now): void
    {
        foreach (Plan::query()->where('owner_id', $user->id)->get() as $plan) {
            // An admin first, and only then anyone else. Without the first attempt a plain
            // member who happens to have joined earlier beats every admin, which hands the
            // Plan to someone the departing owner never promoted.
            $successor = $this->successorFor($plan, $user, MemberRole::Admin)
                ?? $this->successorFor($plan, $user, null);

            if ($successor === null) {
                $plan->forceFill([
                    'status' => PlanStatus::Archived->value,
                    'archived_at' => $now,
                ])->save();

                continue;
            }

            $plan->forceFill(['owner_id' => $successor->user_id])->save();
            $successor->forceFill(['role' => MemberRole::Owner->value])->save();
        }
    }

    /**
     * Longest-standing active member, optionally restricted to a role.
     *
     * An `if`, not ->when($role !== null, fn () => ...): a closure captures $role as the
     * nullable it is declared to be, so $role->value inside one is an access on a possible
     * null that PHPStan is right to reject and that only a cast or an inline @var would
     * silence. The narrowing is free this way.
     *
     * joined_at ascending, then id: Postgres sorts NULLs last on ASC, so an active row with
     * no joined_at loses to every row that has one rather than winning, and id breaks the
     * tie two members who joined in the same microsecond would otherwise leave to chance.
     */
    private function successorFor(Plan $plan, User $departing, ?MemberRole $role): ?PlanMember
    {
        $candidates = PlanMember::query()
            ->where('plan_id', $plan->id)
            ->where('user_id', '!=', $departing->id)
            // Active only: handing a Plan to someone who was invited and never accepted gives
            // it an owner who cannot see it.
            ->where('status', MemberStatus::Active->value)
            // ...and the row saying `active` is not the same thing as the ACCOUNT being
            // usable. This method filtered only plan_members.status, which left two ways to
            // hand a Plan to someone who can never administer it:
            //
            // A SOFT-DELETED member. This method marks the DEPARTING user's rows `left`, not
            // anyone else's, so a member who already deleted their own account still has an
            // `active` row here. Two members of one Plan both calling DELETE /api/v1/me is
            // not an exotic race - it is the ordinary case of two people leaving - and it
            // committed a live, `active`, multi-member Plan whose owner_id names a
            // soft-deleted row. That Plan then reaches the day-30 purge, where it is either
            // destroyed (what PurgeDeletedUsersCommand used to do) or a permanent RESTRICT
            // failure. whereHas('user', ...) is what closes it: the relation respects User's
            // SoftDeletes global scope, so a deleted account has no matching row at all.
            //
            // A SUSPENDED member. Login::execute() refuses a suspended account outright, so
            // the new owner cannot sign in to administer the Plan they were just handed -
            // exactly the defect the `active` filter above exists to prevent, by a different
            // route. suspended_at is a live concept, not a future one.
            //
            // whereHas rather than a join, because the SoftDeletes scope is what does half
            // the work here and a manual join would have to restate `deleted_at IS NULL`
            // alongside this `suspended_at IS NULL` - two copies of one rule, free to
            // disagree, in the method where disagreeing is most expensive.
            ->whereHas('user', fn (Builder $candidate) => $candidate->whereNull('suspended_at'));

        if ($role !== null) {
            $candidates->where('role', $role->value);
        }

        return $candidates->orderBy('joined_at')->orderBy('id')->first();
    }
}
