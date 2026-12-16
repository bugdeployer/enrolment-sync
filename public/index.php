<?php

declare(strict_types=1);

use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Delivery\Http\ResponseEmitter;

require __DIR__ . '/../vendor/autoload.php';

$kernel = require __DIR__ . '/../bootstrap.php';

(new ResponseEmitter())->emit($kernel->handle(Request::fromServer($_SERVER)));
