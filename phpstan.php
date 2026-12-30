<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    ->withExcludePaths([
        'tests/Fixtures/MacroableFootgun',
    ])
    ->withAdditionalPaths([
        'benchmarks',
    ])
    ->withParameters([
        'type_coverage' => ['constant' => 0],
    ])
    ->withIgnoredError(identifier: 'ternary.condNotBoolean')
    // FluentRuleContract's when/unless match Laravel's Conditionable trait
    // signature exactly (untyped $value, no return type) — adding native
    // types here would break LSP compatibility with the trait.
    ->withIgnoredError(identifier: 'typeCoverage.paramTypeCoverage', paths: ['src/Contracts/FluentRuleContract.php'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'typeCoverage.returnTypeCoverage', paths: ['src/Contracts/FluentRuleContract.php'], reportUnmatched: false)
    // HasFluentRules::safe() overrides FormRequest::safe(), which has no
    // return type. A native one would break a subclass that overrides
    // safe() without a return type.
    ->withIgnoredError(identifier: 'typeCoverage.returnTypeCoverage', paths: ['src/HasFluentRules.php'], reportUnmatched: false)
    // Laravel's ValidatedInput is generic only in projects that use
    // calebdw/phpstan-laravel. Larastan, which this package uses, has no
    // template for it.
    ->withIgnoredError(identifier: 'generics.notCompatible', paths: ['src/ValidatedInput.php'], reportUnmatched: false)
    // Pest $this->fail() in closures — PHPStan can't resolve $this to TestCase
    ->withIgnoredError(identifier: 'method.notFound', paths: ['tests/'], reportUnmatched: false)
    // PHPUnit's AssertionFailedError / ExpectationFailedException are marked @internal
    // but legitimately referenced from tests when asserting on assertion failures
    ->withIgnoredError(identifier: 'classConstant.internalClass', paths: ['tests/'], reportUnmatched: false)
    // Pest higher-order expectations and test helpers return mixed
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'staticMethod.dynamicCall', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'offsetAccess.nonOffsetAccessible', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'property.nonObject', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'property.notFound', paths: ['tests/'], reportUnmatched: false)
    ->build();
