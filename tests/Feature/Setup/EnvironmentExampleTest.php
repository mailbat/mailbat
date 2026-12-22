<?php

use Dotenv\Dotenv;

test('the example environment files are safe to go live with as they are', function (string $file) {
    $values = Dotenv::parse((string) file_get_contents(base_path($file)));

    expect($values)->toMatchArray([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'LOG_LEVEL' => 'warning',
    ]);
})->with([
    'the manual installation' => ['.env.example'],
    'docker' => ['.env.docker.example'],
]);
