<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Concerns\ScansFixtureApp;
use DewaldHugo\Sunset\Tests\TestCase;

pest()->extend(TestCase::class)->use(ScansFixtureApp::class)->in('Feature');
