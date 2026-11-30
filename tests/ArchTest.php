<?php

declare(strict_types=1);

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
