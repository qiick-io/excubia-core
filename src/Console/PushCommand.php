<?php

declare(strict_types=1);

namespace Qiick\Excubia\Console;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Data\HealthReportData;
use Qiick\Excubia\Data\LaravelPostureData;
use Qiick\Excubia\Enums\ExitCodeEnum;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Exceptions\LockfileNotFoundException;
use Qiick\Excubia\Services\ReportPushService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `excubia push`: run the checks like `excubia check` and send the report
 * to the user's own `excubia-app`. The Artisan alias calls `runWithOptions`.
 *
 * Exit codes: 0 sent (whatever the findings), 2 configuration error,
 * 3 the app rejected the token or did not accept the report, or, with
 * `--strict`, a data source failure skipped a check (nothing is sent).
 * `EXCUBIA_APP_URL` / `EXCUBIA_APP_TOKEN` win over the `app` keys of
 * `excubia.json`, so CI can override a committed file.
 * `--deploy` marks the report as a deploy: it carries `deployedAt` (the
 * push time) next to its `release`, so the app can draw a deploy marker.
 *
 * @internal
 */
final class PushCommand extends Command
{
    /**
     * @param  array<string, string>|null  $environment  tests pass variables here; null reads getenv()
     * @param  (Closure(HealthReportData): void)|null  $reportListener  passed to the scan (see CheckCommand)
     * @param  LaravelPostureData|null  $laravelPosture  set by `excubia:push` from the booted app
     *
     * @internal
     */
    public function __construct(
        private readonly ?HttpClientContract $httpClient = null,
        private readonly ?DateTimeImmutable $now = null,
        private readonly ?array $environment = null,
        private readonly ?Closure $reportListener = null,
        private readonly ?LaravelPostureData $laravelPosture = null,
    ) {
        parent::__construct();
    }

    /** @internal */
    protected function configure(): void
    {
        $this->setName('push')
            ->setDescription('Run the checks and send the report to your excubia-app.')
            ->addArgument('path', InputArgument::OPTIONAL, 'Project directory')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'Config file')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Do not send, exit 3, when a data source failure skipped a check')
            ->addOption('deploy', null, InputOption::VALUE_NONE, 'Mark the report as a deploy (adds deployedAt)');
    }

    /** @internal */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getArgument('path');
        $config = $input->getOption('config');

        return $this->runWithOptions(
            is_string($path) ? $path : null,
            ['config' => is_string($config) ? $config : null, 'strict' => (bool) $input->getOption('strict'), 'deploy' => (bool) $input->getOption('deploy')],
            $output,
        );
    }

    /**
     * With `--strict` (or `strict: true`) a check skipped because a data
     * source failed stops the push before anything is sent: the app would
     * otherwise store an incomplete report as if it were the full picture.
     *
     * @param  array{config?: string|null, strict?: bool, deploy?: bool}  $options
     *
     * @internal
     */
    public function runWithOptions(?string $path, array $options, OutputInterface $output): int
    {
        $now = $this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $checkCommand = new CheckCommand($this->httpClient, $now, $this->reportListener, $this->laravelPosture, $this->environment);
        $isDeploy = $options['deploy'] ?? false;

        try {
            $scan = $checkCommand->scan($path, ['config' => $options['config'] ?? null, 'strict' => $options['strict'] ?? false], $output);

            if ($scan['configuration']->isStrict && $scan['report']->dataSourceFailures() !== []) {
                CheckCommand::writeError($output, $scan['report']->dataSourceFailureMessage());
                CheckCommand::writeError($output, 'The report was not sent.');

                return ExitCodeEnum::DataSourceFailure->value;
            }

            $report = $isDeploy ? $scan['report']->withDeployedAt($now) : $scan['report'];

            if ($isDeploy && $report->release === null) {
                CheckCommand::writeError($output, 'No release identifier was found, so the deploy marker has none. Set EXCUBIA_RELEASE or release in excubia.json.');
            }

            $batchId = (new ReportPushService($checkCommand->httpClient($output)))->push(
                $report,
                $this->environmentValue('EXCUBIA_APP_URL') ?? $scan['configuration']->appUrl,
                $this->environmentValue('EXCUBIA_APP_TOKEN') ?? $scan['configuration']->appToken,
                $now,
            );
        } catch (InvalidConfigurationException|LockfileNotFoundException $exception) {
            CheckCommand::writeError($output, $exception->getMessage());

            return $exception->getCode();
        } catch (DataSourceUnavailableException $exception) {
            CheckCommand::writeError($output, $exception->getMessage());

            return ExitCodeEnum::DataSourceFailure->value;
        }

        $output->writeln(($isDeploy ? 'Deploy marker and report' : 'Report').' sent to excubia-app (batch '.$batchId.').');

        return self::SUCCESS;
    }

    /** @internal */
    private function environmentValue(string $name): ?string
    {
        $value = $this->environment !== null ? ($this->environment[$name] ?? null) : getenv($name);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
