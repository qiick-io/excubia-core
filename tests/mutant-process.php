<?php

declare(strict_types=1);

// Adapted from qiick-io/laravel-access tests/mutant-process.php at 26eb653.
use Pest\Mutate\Support\StreamWrapper;
use PHPUnit\Event\Facade;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

$mutatedSource = getenv('PEST_MUTATION_TESTING');

if ($mutatedSource === false) {
    return;
}

if (in_array($mutatedSource, get_included_files(), true)) {
    throw new RuntimeException('The test bootstrap loaded the source before Pest could substitute its mutant.');
}

Facade::instance()->registerSubscriber(new readonly class($mutatedSource) implements ExecutionStartedSubscriber
{
    public function __construct(private string $mutatedSource) {}

    public function notify(ExecutionStarted $event): void
    {
        $mutantRunLog = getenv('MUTANT_RUN_LOG');

        if ($mutantRunLog !== false) {
            $result = $event->testSuite()->count() === 0 ? 'empty' : 'started';
            file_put_contents($mutantRunLog, $result."\n", FILE_APPEND | LOCK_EX);
        }

        // Once the mutant is loaded, native filesystem behavior is needed by lockfile and CLI tests.
        require_once $this->mutatedSource;
        StreamWrapper::disable();
    }
});
