<?php

declare(strict_types=1);
use DewaldHugo\Sunset\Contracts\Redactor;

arch('every source file declares strict types')
    ->expect('DewaldHugo\Sunset')
    ->toUseStrictTypes();

arch('source code does not call env()')
    ->expect('env')
    ->not->toBeUsedIn('DewaldHugo\Sunset');

arch('no debugging helpers are left in source code')
    ->expect(['dd', 'dump', 'var_dump', 'ray', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('value objects are final and read-only')
    ->expect([
        'DewaldHugo\Sunset\Catalog\ModelRecord',
        'DewaldHugo\Sunset\Catalog\ModelResolution',
        'DewaldHugo\Sunset\Catalog\NormalizedModelId',
    ])
    ->toBeFinal()
    ->toBeReadonly();

arch('contracts are interfaces')
    ->expect('DewaldHugo\Sunset\Contracts')
    ->toBeInterfaces();

arch('enums are enums')
    ->expect('DewaldHugo\Sunset\Enums')
    ->toBeEnums();

arch('every shipped redactor implements the contract and is final')
    ->expect('DewaldHugo\Sunset\Redaction\Redactors')
    ->toImplement(Redactor::class)
    ->toBeFinal();

arch('the capture code never reads the environment or prints anything')
    ->expect(['env', 'dd', 'dump', 'var_dump', 'print_r', 'echo'])
    ->not->toBeUsedIn('DewaldHugo\Sunset\Capture')
    ->not->toBeUsedIn('DewaldHugo\Sunset\Redaction');

arch('the capture code does not use the Crypt facade, which would always use the app key')
    ->expect('Illuminate\Support\Facades\Crypt')
    ->not->toBeUsedIn('DewaldHugo\Sunset');

arch('the without-capture attribute is an attribute')
    ->expect('DewaldHugo\Sunset\Attributes')
    ->toBeFinal();
