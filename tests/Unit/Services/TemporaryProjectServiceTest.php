<?php

declare(strict_types=1);

use Qiick\Excubia\Tests\Support\TemporaryProjectService;

it('removes nested temporary project fixtures at cleanup', function () {
    $project = temporaryProject(['storage/excubia/report.json' => '{}']);
    expect($project.'/storage/excubia/report.json')->toBeFile();

    TemporaryProjectService::cleanUp();

    expect($project)->not->toBeDirectory();
});
