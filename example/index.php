<?php

// composer install && DATAPLOT_KEY=dp_… DATAPLOT_HOST=https://… php -S localhost:3000 example/index.php

declare(strict_types=1);

use DataPlot\DataPlot;

require __DIR__ . '/../vendor/autoload.php';

DataPlot::initialize((string) getenv('DATAPLOT_KEY'), (string) getenv('DATAPLOT_HOST'), debug: true);

// Use the ID of whoever is signed in here.
$visitor = DataPlot::person(
    'user_123',
    ip: $_SERVER['REMOTE_ADDR'],
    userAgent: $_SERVER['HTTP_USER_AGENT'] ?? null,
);
$visitor->track(name: 'Invoice opened', properties: ['path' => $_SERVER['REQUEST_URI']]);

echo "Recorded. The log shows when it is sent.\n";
