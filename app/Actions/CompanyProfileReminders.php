<?php

namespace App\Actions;

use App\Models\User;
use App\Models\Workspace;
use App\Notifications\CompleteCompanyProfile;
use App\WorkspaceRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class CompanyProfileReminders
{
    public const string GOOGLE_REGISTRATION = 'profile_reminder.new_google_owner';

    public static function request(User $user, Workspace $workspace): void
    {
        if (! config()->boolean('notifications.profile_reminder') || $user->is_support_staff) {
            return;
        }

        DB::table('company_profile_reminders')->insert([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'email_fingerprint' => self::fingerprint($user),
            'requested_at' => now(),
            'due_at' => $user->email_verified_at?->copy()->addHours(48),
        ]);
    }

    public static function verified(User $user): void
    {
        if (! config()->boolean('notifications.profile_reminder') || $user->email_verified_at === null) {
            return;
        }

        self::pending($user->id)
            ->whereNull('due_at')
            ->where('email_fingerprint', self::fingerprint($user))
            ->update(['due_at' => $user->email_verified_at->copy()->addHours(48)]);
    }

    public static function canCancel(User $user, Workspace $workspace): bool
    {
        return config()->boolean('notifications.profile_reminder')
            && self::pending($user->id)->where('workspace_id', $workspace->id)->exists();
    }

    public static function cancel(User $user, Workspace $workspace): void
    {
        self::pending($user->id)->where('workspace_id', $workspace->id)->update(['cancelled_at' => now()]);
    }

    public function enqueueDue(): int
    {
        if (! config()->boolean('notifications.profile_reminder')) {
            return 0;
        }

        $count = 0;
        $due = DB::table('company_profile_reminders')
            ->whereNull('queued_at')->whereNull('cancelled_at')->whereNull('attempted_at')
            ->where('due_at', '<=', now());

        foreach ($due->lazyById(100, 'user_id') as $row) {
            $owner = $this->eligibleOwner($row->user_id, $row->workspace_id, $row->email_fingerprint);
            if ($owner === null) {
                self::pending($row->user_id)->whereNull('queued_at')->update(['cancelled_at' => now()]);

                continue;
            }

            if (self::pending($owner->id)->whereNull('queued_at')->update(['queued_at' => now()]) !== 1) {
                continue;
            }

            try {
                $owner->notify(new CompleteCompanyProfile($row->workspace_id));
                $count++;
            } catch (Throwable $exception) {
                self::pending($owner->id)->update(['queued_at' => null]);
                throw $exception;
            }
        }

        return $count;
    }

    /** Claim once before contacting the mailer, even if the same queue message is delivered twice. */
    public function claim(User $user, int $workspaceId): bool
    {
        if (! config()->boolean('notifications.profile_reminder')) {
            return false;
        }

        return DB::transaction(function () use ($user, $workspaceId): bool {
            $row = self::pending($user->id)->where('workspace_id', $workspaceId)
                ->whereNotNull('queued_at')->where('due_at', '<=', now())->lockForUpdate()->first();

            if ($row === null) {
                return false;
            }

            if ($this->eligibleOwner($user->id, $workspaceId, $row->email_fingerprint) === null
                || ! hash_equals($row->email_fingerprint, self::fingerprint($user))) {
                self::pending($user->id)->update(['cancelled_at' => now()]);

                return false;
            }

            return self::pending($user->id)->update(['attempted_at' => now()]) === 1;
        });
    }

    private static function pending(int $userId): Builder
    {
        return DB::table('company_profile_reminders')->where('user_id', $userId)
            ->whereNull('attempted_at')->whereNull('cancelled_at');
    }

    private function eligibleOwner(int $userId, int $workspaceId, string $fingerprint): ?User
    {
        $owner = User::query()->whereKey($userId)->whereNotNull('email_verified_at')
            ->where('current_workspace_id', $workspaceId)->where('is_support_staff', false)
            ->whereHas('workspaceMemberships', fn ($query) => $query->where('workspace_id', $workspaceId)
                ->where('is_active', true)->where('role', WorkspaceRole::Owner))
            ->whereHas('currentWorkspace', fn ($query) => $query->where('created_by_user_id', $userId)
                ->where(fn ($review) => $review->whereNull('is_test_account')->orWhere('is_test_account', false))
                ->whereDoesntHave('legalEntities', fn ($profiles) => $profiles->whereNotNull('onboarding_completed_at')))
            ->first();

        return $owner !== null && hash_equals($fingerprint, self::fingerprint($owner)) ? $owner : null;
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', Str::lower(trim($user->email)), config()->string('app.key'));
    }
}
