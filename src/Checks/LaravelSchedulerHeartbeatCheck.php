<?php

declare(strict_types=1);

namespace Qiick\Excubia\Checks;

use Qiick\Excubia\Contracts\HealthCheckContract;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\LaravelPostureData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;

/**
 * Warns at medium when the scheduler has not run `excubia:heartbeat` (which
 * the service provider schedules every 15 minutes by default) for more than
 * `checks.laravel-scheduler-heartbeat.staleAfterMinutes` (default two heartbeat
 * intervals, at least 10), or
 * has never run it. Also warns at medium when an excubia-app URL is set but
 * the schedule does not run `excubia:push` at least once a day: the
 * app then only receives reports at deploys and shows them as stale.
 *
 * @internal
 */
final class LaravelSchedulerHeartbeatCheck implements HealthCheckContract
{
    /** @internal */
    public function id(): string
    {
        return 'laravel-scheduler-heartbeat';
    }

    /** @internal */
    public function name(): string
    {
        return 'Scheduler heartbeat';
    }

    /** @internal */
    public function run(ProjectSnapshotData $projectSnapshot, ExcubiaConfigurationData $configuration): CheckResultData
    {
        $posture = $projectSnapshot->laravelPosture;

        if ($posture === null) {
            return CheckResultData::skipped($this->id(), $this->name(), 'scheduler', LaravelPostureData::REQUIRES_ARTISAN_MESSAGE);
        }

        if (! $posture->isSchedulerHeartbeatReadable) {
            return CheckResultData::skipped($this->id(), $this->name(), 'scheduler', 'The cache store that holds the scheduler heartbeat could not be read.');
        }

        $findings = [];

        if ($posture->schedulerHeartbeatAt === null) {
            $findings[] = $this->heartbeatFinding('The scheduler has never run excubia:heartbeat.', null);
        } else {
            $ageMinutes = intdiv(max(0, $posture->collectedAt->getTimestamp() - $posture->schedulerHeartbeatAt->getTimestamp()), 60);

            if ($ageMinutes > $configuration->schedulerHeartbeatStaleAfterMinutes) {
                $findings[] = $this->heartbeatFinding('The scheduler last ran '.$ageMinutes.' minutes ago.', $ageMinutes);
            }
        }

        if ($posture->isExcubiaPushScheduledDaily === false) {
            $findings[] = new FindingData(
                checkId: $this->id(),
                severity: SeverityEnum::Medium,
                status: FindingStatusEnum::Warn,
                subject: 'excubia:push',
                message: 'An excubia-app URL is set, but the schedule does not run excubia:push at least once a day, so excubia-app only receives reports when you push by hand or deploy.',
                fixHint: "Add Schedule::command('excubia:push')->daily(); to routes/console.php.",
                evidenceUrl: 'https://laravel.com/docs/scheduling#scheduling-artisan-commands',
            );
        }

        return CheckResultData::fromFindings($this->id(), $this->name(), $findings);
    }

    /**
     * `$minutesSinceLastRun` is null when the heartbeat was never written.
     *
     * @internal
     */
    private function heartbeatFinding(string $message, ?int $minutesSinceLastRun): FindingData
    {
        return new FindingData(
            checkId: $this->id(),
            severity: SeverityEnum::Medium,
            status: FindingStatusEnum::Warn,
            subject: 'scheduler',
            message: $message,
            fixHint: 'Run php artisan schedule:run every minute (cron) or keep php artisan schedule:work running.',
            evidenceUrl: 'https://laravel.com/docs/scheduling#running-the-scheduler',
            details: ['minutesSinceLastRun' => $minutesSinceLastRun],
        );
    }
}
