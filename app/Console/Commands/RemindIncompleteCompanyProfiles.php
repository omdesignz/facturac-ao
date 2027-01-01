<?php

namespace App\Console\Commands;

use App\Actions\CompanyProfileReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('onboarding:remind')]
#[Description('Queue the single requested reminder for owners with an unfinished company profile.')]
class RemindIncompleteCompanyProfiles extends Command
{
    public function handle(CompanyProfileReminders $reminders): int
    {
        $this->info('Reminders queued: '.$reminders->enqueueDue());

        return self::SUCCESS;
    }
}
