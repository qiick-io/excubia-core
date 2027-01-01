<?php

declare(strict_types=1);

use Qiick\Excubia\Tests\Support\TemporaryProjectService;

it('removes nested temporary project fixtures at cleanup', function () {
    $project = temporaryProject(['storage/excubia/report.json' => '{}']);
    expect($project.'/storage/excubia/report.json')->toBeFile();

    TemporaryProjectService::cleanUp();

    expect($project)->not->toBeDirectory();
});

it('removes a fixture symlink without deleting its target outside the project', function () {
    $outsideFile = tmpfile();
    expect($outsideFile)->toBeResource();

    try {
        $target = stream_get_meta_data($outsideFile)['uri'];
        $project = temporaryProject([]);
        expect(symlink($target, $project.'/outside'))->toBeTrue();

        TemporaryProjectService::cleanUp();

        expect($project)->not->toBeDirectory()
            ->and($target)->toBeFile();
    } finally {
        fclose($outsideFile);
    }
});
