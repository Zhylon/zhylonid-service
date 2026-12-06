<?php

namespace Zhylon\ZhylonIdService\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Zhylon\ZhylonIdService\Enums\OnFailure;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdRegistrationContract;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUserDeletedException;

/**
 * Reports emails verified in the app to ZhylonID (markEmailVerified), for users whose
 * verification has not been reported yet. Meant to run nightly; a report missed during the
 * day (ZhylonID unreachable) is sent the next night.
 *
 * A user counts as reported only after ZhylonID confirmed it. Unknown or deleted users are
 * listed and stay unreported.
 */
class PushVerificationsCommand extends Command
{
    protected $signature = 'zhylon-id:push-verifications
        {--dry-run : Only count the users that would be reported. Sends and writes nothing.}';

    protected $description = 'Report email verifications done in this app to ZhylonID.';

    public function handle(ZhylonIdRegistrationContract $service): int
    {
        $modelClass = (string) config('zhylonid-service.sync.user_model');
        $idColumn = (string) config('zhylonid-service.sync.id_column', 'zhylon_id');
        $verifiedColumn = config('zhylonid-service.verification.verified_column', 'email_verified_at');
        $reportedColumn = config('zhylonid-service.verification.reported_column');

        if ('' === $modelClass || ! class_exists($modelClass)) {
            $this->error("Configured user model [{$modelClass}] does not exist. Set ZHYLONID_SERVICE_USER_MODEL.");

            return self::FAILURE;
        }

        if (! is_string($verifiedColumn) || '' === $verifiedColumn) {
            $this->error('No verified column configured. Set ZHYLONID_SERVICE_VERIFIED_COLUMN (default email_verified_at).');

            return self::FAILURE;
        }

        if (! is_string($reportedColumn) || '' === $reportedColumn) {
            $this->error('No reported column configured. Add a nullable timestamp column (e.g. zhylon_verification_reported_at) to the users table and set ZHYLONID_SERVICE_REPORTED_COLUMN.');

            return self::FAILURE;
        }

        if (OnFailure::Allow === OnFailure::fromConfig(config('zhylonid-service.on_failure'))) {
            $this->error('Refusing to run while on_failure=allow is set. Run it with ZHYLONID_SERVICE_ON_FAILURE=block.');

            return self::FAILURE;
        }

        $query = $modelClass::query()
            ->whereNotNull($idColumn)
            ->whereNotNull($verifiedColumn)
            ->whereNull($reportedColumn);

        if ($this->option('dry-run')) {
            $this->warn('Dry run — nothing will be sent or written.');
            $this->info('Would be reported to ZhylonID: '.$query->count());

            return self::SUCCESS;
        }

        $reported = 0;
        $unknown = collect();
        $deleted = collect();

        try {
            $query->select(['id', $idColumn, $reportedColumn])
                ->chunkById(200, function (Collection $users) use ($service, $idColumn, $reportedColumn, &$reported, $unknown, $deleted) {
                    foreach ($users as $user) {
                        try {
                            $status = $service->markEmailVerified((string) $user->{$idColumn});
                        } catch (ZhylonIdUserDeletedException) {
                            $deleted->push($user);

                            continue;
                        }

                        if (null === $status) {
                            $unknown->push($user);

                            continue;
                        }

                        $user->{$reportedColumn} = $user->freshTimestamp();
                        $user->save();
                        $reported++;
                    }
                });
        } catch (ZhylonIdUnavailableException $e) {
            $status = null === $e->status ? '' : ", HTTP {$e->status}";
            $this->error("ZhylonID is unavailable ({$e->reason->value}{$status}). Stopped after {$reported} report(s); the rest is sent on the next run.");
            $this->listSkipped($unknown, $deleted, $idColumn);

            return self::FAILURE;
        }

        $this->listSkipped($unknown, $deleted, $idColumn);
        $this->info("Done. {$reported} verification(s) reported to ZhylonID.");

        return self::SUCCESS;
    }

    private function listSkipped(Collection $unknown, Collection $deleted, string $idColumn): void
    {
        foreach (['Unknown in ZhylonID (not reported)' => $unknown, 'Deleted in ZhylonID (not reported)' => $deleted] as $label => $users) {
            if ($users->isEmpty()) {
                continue;
            }

            $this->warn("{$label}: {$users->count()}");
            $this->table(['ID', 'ZhylonID'], $users->map(fn ($user) => [$user->getKey(), $user->{$idColumn}])->all());
        }
    }
}
