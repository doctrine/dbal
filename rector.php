<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withRules([
        AddArrayFunctionClosureParamTypeRector::class,
        AddArrowFunctionReturnTypeRector::class,
        ClosureReturnTypeRector::class,
        FinalizeTestCaseClassRector::class,
    ])
    ->withSkip([
        // extended by other test classes
        FinalizeTestCaseClassRector::class => [
            __DIR__ . '/tests/Platforms/MariaDB1052PlatformTest.php',
            __DIR__ . '/tests/Platforms/MariaDB110700PlatformTest.php',
            __DIR__ . '/tests/Platforms/MariaDBPlatformTest.php',
            __DIR__ . '/tests/Platforms/MySQLPlatformTest.php',
        ],
    ]);
