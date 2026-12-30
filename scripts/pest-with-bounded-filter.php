#!/usr/bin/env php
<?php

declare(strict_types=1);

// Adapted from qiick-io/laravel-access scripts/pest-with-bounded-filter.php at 26eb653.

namespace Pest\Mutate\Repositories {
    /**
     * Pest's default subprocess deadline assumes that the initial parallel suite and a
     * serial mutant take nearly the same time. Leave time for the test-level limit too.
     */
    class TelemetryRepository
    {
        private float $initialTestSuiteDuration;

        public function initialTestSuiteDuration(float $duration): void
        {
            $this->initialTestSuiteDuration = $duration;
        }

        public function getInitialTestSuiteDuration(): float
        {
            return min($this->initialTestSuiteDuration * 5, 30) + \MAXIMUM_TEST_SECONDS;
        }
    }
}

namespace {
    const MAXIMUM_FILTER_BYTES = 30_000;
    // The full unmodified suite takes about 17 seconds and validates this per-test limit.
    const MAXIMUM_TEST_SECONDS = 15;

    $temporaryRoot = getenv('MUTATION_TEMP_DIRECTORY');

    if ($temporaryRoot !== false) {
        // The default response cache is per user under sys_get_temp_dir(). A mutant can
        // write to it even when the ordinary test passes --no-cache to the command.
        $processTemporaryDirectory = $temporaryRoot.DIRECTORY_SEPARATOR.bin2hex(random_bytes(8));

        if (! mkdir($processTemporaryDirectory, 0700)) {
            throw new RuntimeException('Could not isolate the mutation process temporary directory.');
        }

        putenv('TMPDIR='.$processTemporaryDirectory);
        $_ENV['TMPDIR'] = $_SERVER['TMPDIR'] = $processTemporaryDirectory;
    }

    $isMutantProcess = getenv('PEST_MUTATION_TESTING') !== false;

    foreach ($_SERVER['argv'] as $position => $argument) {
        // Pest forwards the worker count to a serial mutant, where PHPUnit rejects it.
        if ($isMutantProcess && str_starts_with($argument, '--processes=')) {
            unset($_SERVER['argv'][$position]);

            continue;
        }

        if (str_starts_with($argument, '--filter=') && strlen($argument) > MAXIMUM_FILTER_BYTES) {
            // PCRE can't compile a pattern this large. Select the covering test classes instead.
            preg_match_all('/(?<=["|])\w+(?=::)/', $argument, $testClasses);
            $_SERVER['argv'][$position] = '--filter="\b('.implode('|', array_unique($testClasses[0])).')::"';
        }
    }

    if ($isMutantProcess) {
        $_SERVER['argv'] = array_values($_SERVER['argv']);
        array_push($_SERVER['argv'], '--enforce-time-limit', '--default-time-limit='.MAXIMUM_TEST_SECONDS, '--fail-on-risky', '--stop-on-risky');

        if (! getenv('IS_MUTATION_BASELINE')) {
            $_SERVER['argv'][] = '--order-by=defects';
        }
    }

    require dirname(__DIR__).'/vendor/bin/pest';
}
