<?php

declare(strict_types=1);

use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\Closure\ClosureDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\FuncCall\ConsistentImplodeRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\Php70\Rector\Variable\WrapVariableVariableNameInCurlyBracesRector;
use Rector\Php80\Rector\Class_\StringableForToStringRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;
use Rector\Php80\Rector\NotIdentical\StrContainsRector;
use Rector\Php80\Rector\Ternary\GetDebugTypeRector;
use Rector\Php80\Rector\Ternary\TernaryToNullsafeCoalesceRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\NarrowUnusedSetUpDefinedPropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertIssetToSpecificMethodRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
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
        ArrayToFirstClassCallableRector::class,
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class,
        AssertEqualsToSameRector::class,
        AssertIssetToSpecificMethodRector::class,
        ClassOnObjectRector::class,
        ClosureDelegatingCallToFirstClassCallableRector::class,
        ClosureReturnTypeRector::class,
        ConsistentImplodeRector::class,
        FinalizeTestCaseClassRector::class,
        FunctionFirstClassCallableRector::class,
        GetDebugTypeRector::class,
        NarrowObjectReturnTypeRector::class,
        NarrowUnusedSetUpDefinedPropertyRector::class,
        PrivatizeFinalClassPropertyRector::class,
        ReadOnlyClassRector::class,
        ReadOnlyPropertyRector::class,
        StrContainsRector::class,
        StringableForToStringRector::class,
        TernaryToNullsafeCoalesceRector::class,
        WrapVariableVariableNameInCurlyBracesRector::class,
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
