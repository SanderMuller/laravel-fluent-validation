# Changelog

All notable changes to `laravel-fluent-validation` will be documented in this file.

## 1.63.3 - 2027-01-01

### Changed

- Made `gt`, `gte`, `lt` and `lte` faster in `FluentValidator` and in some form requests with `HasFluentRules`, when they compare the text or arrays of two fields in a list item, such as `string|lte:items.*.long`.

### Fixed

- Fixed the validated data leaving out a whole list with an `array` rule when an `exclude` rule removes every item field that has a rule. Laravel keeps the other fields of each item.
  - With an escaped dot in a rule key, such as `a\.b`: affects `RuleSet` in 1.56.0 to 1.63.2.
  - With a rule on a field of an object, such as `author.name`: affects `RuleSet` and form requests with `HasFluentRules` in 1.63.0 to 1.63.2.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.63.2...1.63.3

## 1.63.2 - 2027-01-01

### Fixed

- Fixed a `TypeError` for a closure with a typed value, such as `int $value`, when the input is `"5"`. The value is now converted to the type, as in Laravel.
  - Closure rules: affects `RuleSet` and list fields in form requests with `HasFluentRules`, in 1.56.0 to 1.63.1.
  - `Rule::forEach()` closures: affects `RuleSet` in 1.45.1 to 1.63.1, and `FluentValidator` and form requests with `HasFluentRules` in 0.4.0 to 1.63.1.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.63.1...1.63.2

## 1.63.1 - 2027-01-01

### Fixed

- Fixed `gt`, `gte`, `lt` and `lte` against another field accepting a number that Laravel rejects, when the field has a `string` rule and no numeric rule. The text lengths were compared instead of the numbers: `string|lte:max` accepted `"20"` with `"10"` in `max`. Affects `RuleSet` in 1.10.0 to 1.63.0 and form requests with `HasFluentRules` in 1.48.0 to 1.63.0. Data that passed before can now fail.
- Fixed a `TypeError` in `RuleSet`, `FluentValidator` and form requests with `HasFluentRules` for some rules on a field with an integer key, such as `7` or `rows.*.0`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.63.0...1.63.1

## 1.63.0 - 2026-12-31

### Changed

- `RuleSet` now returns the fields of a list item in the order of the rules, as Laravel does. Keys and values stay the same, but code that reads fields by position can change. See [UPGRADING](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-163-from-162).
- That order makes `RuleSet::validate()` slower on large nested arrays: up to about 250x faster than Laravel, was about 400x.
- Made about 25 more rules faster, such as `url`, `json`, `decimal`, `starts_with` and `size`.
- Made `min`, `max` and `between` faster on fields without a type rule.
- Made `distinct` faster when all values differ.
- Made form requests with Laravel's enum rule faster.
- Made `RuleSet` faster for top-level rule lists, nested keys such as `address.city`, and conditional rules.

### Fixed

- Fixed conditional rules such as `exclude_if` treating two different whole numbers above 2^53 as equal.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.62.0...1.63.0

## 1.62.0 - 2026-12-30

### Added

- Added a `TValidated` template to `ValidatedInput`, so `RuleSet::check()->safe()` keeps the validated shape in PHPStan (#64).

### Changed

- Wildcard arrays with simple rules validate two to three times faster, up to about 400x faster than Laravel.
- Form requests with `HasFluentRules` validate wildcard arrays up to about 125x faster than Laravel, was about 60x.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.61.4...1.62.0

## 1.61.4 - 2026-12-30

### Changed

- Updated the documented speedups for Laravel 13.50, which has a faster validator of its own.

### Fixed

- Fixed `RuleSet`, `FluentValidator` and form requests with `HasFluentRules` accepting some values that Laravel rejects. Data that passed before can now fail.
  - `regex` and `not_regex` accepted a value that the pattern cannot read, such as invalid UTF-8 with the `u` flag. Affects 0.4.0 to 1.61.3.
  - `min`, `max`, `between`, `gt`, `gte`, `lt` and `lte` could accept a number outside the limit when PHP cannot hold it exactly: `INF`, a large exponent, a long decimal, or an integer above 2^53.
  - `numeric` accepted a vertical tab or a form feed after the number on Laravel versions that reject it.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.61.3...1.61.4

## 1.61.3 - 2026-12-29

### Fixed

- Fixed `FluentRule` objects in Laravel's own validator accepting invalid values when a data key holds a dot. A client that chooses its own keys could skip the rule. All earlier versions have this. Data that passed before can now fail. Form requests with `HasFluentRules`, `RuleSet` and `FluentValidator` are not affected in 1.61.2.
  - A rule on a key with text after its last wildcard, such as `items.*.*_id`, did not run.
  - When two data keys gave the same attribute name, the rule could check only one of the values. For example, `a` with `b.x` and `a.b` with `x` both give `items.a.b.x`.
- Fixed slow validation of `FluentRule` objects in Laravel's own validator when a data key holds hundreds of dots.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.61.2...1.61.3

## 1.61.2 - 2026-12-29

### Fixed

- Fixed `FluentRule` objects in Laravel's own validator accepting invalid values when a rule compares two fields of a list item. This affects `same()`, `different()` and the date and size comparisons, in 1.47.2 up to 1.61.1. Data that passed before can now fail. Form requests with `HasFluentRules`, `RuleSet` and `FluentValidator` are not affected.
  - Below a data key with an asterisk, the rule compared with null. A client that chooses its own keys could skip the rule (#63).
  - Two equal arrays whose keys hold a dot or an asterisk counted as different (#63).
  - A rule in `each()` below a wildcard, or under two overlapping rule keys, could compare with the wrong item.
- Fixed `FluentRulesTester` and the Pest expectations rejecting data, rules and errors with integer keys (#61).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.61.1...1.61.2

## 1.61.1 - 2026-12-28

### Fixed

- Fixed PHPStan rejecting data with integer keys, such as a list or a spreadsheet row, in `RuleSet` and `FluentValidator` (#60).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.61.0...1.61.1

## 1.61.0 - 2026-12-28

### Changed

- Data that passed before can now fail, because of the next two changes. See [UPGRADING](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-161-from-160).
- Rules can now read a field below an excluded field in each rule order, as in the next Laravel releases (#59).
- Errors, custom rules and `validated()` now follow the order of the data for rule keys such as `items.*` (#59).
- Made date rules in wildcard items faster.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.60.0...1.61.0

## 1.60.0 - 2026-12-27

### Added

- Added support for a list as the data in `RuleSet`, with rules on `*` and `*.name`.

### Changed

- Requests that passed before can now fail, because of the security fixes and the `items.*.foo_*` fix below.
- Made `RuleSet` and form requests faster for nested lists of plain values, such as `items.*.tags.*`.

### Fixed

- **Security:** fixed skipped rules below a data key that ends in a backslash, such as `{"items": {"a\\": {"price": "bad"}}}`. Whoever sends the request could get invalid, prohibited or excluded values accepted. This affects apps with wildcard rules such as `items.*.price` in form requests with `HasFluentRules`, in `FluentValidator`, in `RuleSet::prepare()` and `expandWildcards()`, and with `FluentRule` objects in Laravel's own validator. `RuleSet::validate()` is affected with rules such as `distinct` or `items.*.*`. Affects 1.0.0 to 1.59.0.
- **Security:** fixed skipped rules for a rule key that starts with `*` and has a second wildcard, such as `*.lines.*.price`. Whoever sends the request could get invalid values accepted. This affects `RuleSet` in 1.0.0 to 1.59.0 and form requests in 1.48.0 to 1.59.0.
- Fixed `distinct` on `*` finding no duplicates in form requests and `FluentValidator`.
- Fixed rules with a wildcard inside a name, such as `items.*.foo_*`, being skipped.
- Fixed `date_equals:items.*.b` in `RuleSet` for the next Laravel 13 release (#58).
- Fixed `validated()` keeping excluded values below data keys with a dot, `*` or backslash.
- Fixed `validated()` in form requests changing the field order of items with an empty list.
- Fixed `RuleSet` messages shortening field names below nested data keys with a dot or `*`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.59.0...1.60.0

## 1.59.0 - 2026-12-26

### Changed

- Livewire and Filament components can now reject data that passed before, because of the first two fixes below.
- `validate()` and `validateOnly()` without rules no longer call the protected `compileFluentRules()`. Override `getRules()` instead (#57).
- Made `validateOnly()` faster in Livewire components with large arrays.

### Fixed

- Fixed Livewire components with fluent rules skipping the rules of Form objects and `#[Validate]` attributes (#57).
- Fixed `distinct` finding no duplicates in Livewire components, also when the rules are passed to `validate()` (#57).
- Fixed PHPStan rejecting a typed rule parameter in the callback of `RuleSet::modify()` (#56).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.58.1...1.59.0

## 1.58.1 - 2026-12-26

### Fixed

- Fixed PHPStan reading `mixed` from `validate()` and `validateOnly()` in Livewire and Filament components. Both now give `array<string, mixed>` (#55).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.58.0...1.58.1

## 1.58.0 - 2026-12-23

### Added

- `nullableBoolean($key, $default = null)` on the input that `safe()` returns. It gives what `boolean()` gives for a filled field, and the default for a blank one, so you can tell "not set" from `false`. The return type is `bool` when the default is a `bool`.

```php
$safe->nullableBoolean('featured');        // true, false, or null when the field is blank
$safe->nullableBoolean('featured', true);  // true when the field is blank
```

### Changed

- The AI guideline that ships with the package now covers `ValidatedInput` and its nullable accessors.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.57.2...1.58.0

## 1.57.2 - 2026-12-23

### Fixed

- Fixed a `QueryException` on PostgreSQL when a wildcard `exists` or `unique` rule follows a rule that already rejects the value, such as `digits:1|exists:products,id` with `abc`. You now get Laravel's validation error, and an open transaction stays usable (#46).

  **Note:** an error such as a missing table now throws only when Laravel reaches the `exists` or `unique` rule. Before, it threw before the rules ran.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.57.1...1.57.2

## 1.57.1 - 2026-12-22

### Fixed

- Fixed a fatal error on Laravel 12.78 when validation runs. Affects 1.56.0 and 1.57.0 (#45).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.57.0...1.57.1

## 1.57.0 - 2026-12-17

<!-- verified-sha: 4435f7bf47be020e0e725466efc3015ecd0d9ebd -->

## Changed

- Aligned the results of the fixes below with Laravel. The [upgrade guide](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-157-from-156) lists what can change.

## Fixed

- Fixed the key order of nested lists in `validated()` of `RuleSet` and form requests.
- Fixed an `after()` callback that another `after()` callback adds not running in `FluentValidator` and form requests.
- Fixed `Rule::when()` closures running more than once per rule key.
- Fixed `Rule::requiredIf()`, `excludeIf()` and `prohibitedIf()` closures running too often, too rarely, or in another order.
- Fixed the closures of conditional rules running again when code reads the rules or runs the validator again.
- Fixed `Rule::when()` closures in `RuleSet` getting data keys with dots or asterisks that Laravel replaces.
- Fixed the validator of a passed `RuleSet::check()` running no rules when code ran it again.
- Fixed `setData()` bringing back the rule labels after `setAttributeNames()`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.56.0...1.57.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.56.0 - 2026-12-17

<!-- verified-sha: 2d78c4cada4e4c167ab092bf0676e5c254150e61 -->

## Changed

- Data that passed can now fail or throw where Laravel does. See the [upgrade guide](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-156-from-155).
- Form requests with `withValidator()` or `after()` now validate with `RuleSet` first.
- Form requests with closures or custom rule objects now validate with `RuleSet` first too.
- A failing form request stops the `RuleSet` pass at the first failing item, so a failure costs less.
- The custom rules of a form request run when it validates, not when Laravel makes the validator.
- Custom rules on item fields run in Laravel's order. Rule sets with them on several fields are slower.
- When `RuleSet` expands the wildcard rules, for example for `distinct`, the other fields keep their fast checks.
- `RuleSet::prepare()` reads the rule of each wildcard pattern once.
- A field with `sometimes` now gets a fast check.
- The cost of `Rule::forEach()` no longer grows with the square of the number of items.
- `RuleSet` validates items with exclude rules faster.
- `in_array` reads the values of the other field once, as Laravel 13.x-dev does (#40).

## Fixed

- `accepted()`, `declined()` and custom implicit rules of `FluentRule` objects in Laravel's `validator()` now fail on an absent field.
- `accepted()->nullable()` now fails on `null`, and a required child of an absent `children()` parent fails.
- The fast checks of `date_equals`, `date_format`, `size`, `alpha` and dates under `Carbon::setTestNow()` now match Laravel.
- A rule that names a field with more asterisks than its own key now throws a `ValueError`, as in Laravel.
- A dependent rule on an item field formats `*`, `%%` and `%` in its parameters as Laravel does.
- `Rule::forEach()`, `Rule::when()`, `Rule::requiredIf()` and `Rule::requiredWith()` on item fields now match Laravel.
- Exclude rules on boolean fields, on parent fields, and on keys with a dot or asterisk now match Laravel.
- On Laravel before 12.77 or 13.47, a field with a dot or asterisk in its data key follows that version.
- A custom rule on an item field now gets the full path, such as `items.0.end`, and the data it reads.
- A failing form request or `RuleSet` no longer runs a custom rule twice.
- `exists()` and `unique()` keep their query constraints on `FluentRule::email()` and on item fields with an exclude rule.
- `FluentValidator` now gets the rules of `Validator::extend()` and the container of the factory.
- `RuleSet` messages of a rule such as `same:items.*.name` on `items.*` now name the field.
- `stopOnFirstFailure()` in `RuleSet` no longer runs a rule object after an earlier failure.
- A callback of `ensureExponentWithinAllowedRangeUsing()` now applies to the fast checks, also when a hook sets it.
- `hasRule()` now gives `true` for a field that an exclude rule removes.
- A hook gets the labels of `FluentRule` objects in `getDisplayableAttribute()` and in its messages.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.55.4...1.56.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.55.4 - 2026-12-14

<!-- verified-sha: ffb0c5ac0bf81b9a6fb1088a798b2ce37f16d5ad -->

## Fixed

- When you validate again with the same `FluentValidator`, for example after `setData()`, a field that an exclude rule removed in an earlier run now leaves the data as it does in Laravel. Laravel keeps those exclusions across runs. Before, the field stayed in `getData()`, so a rule or an after hook that read the data still saw it.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.55.3...1.55.4

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.55.3 - 2026-12-14

<!-- verified-sha: 89a103a80dd51a16969d2fedecbf81378d9efaf6 -->

## Fixed

- Fixed a false error or a false pass for a rule that points at a field below an excluded field. Laravel removes the data of that field when it reaches it, and `FluentValidator` and `FluentFormRequest` now do the same. This affected `required_with`, `required_without`, `required_if`, `required_unless`, `exclude_unless`, and a rule that calls `getData()`.
- A rule that reads the rules through the validator during validation no longer gets the child of an excluded field once Laravel has removed it. This closes the difference that 1.55.2 listed.
- Fixed `RuleSet` for an item field that Laravel's own exclude rule removes, such as `exclude_with`, `exclude_without`, `exclude` or `Rule::excludeIf()`. The field now leaves `validate()` and `check()->validated()`. Before, a later item could also skip its rules for that field, so an invalid value passed.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.55.2...1.55.3

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.55.2 - 2026-12-14

<!-- verified-sha: 1e5bbfadae4f1df1fc73f9cfe6300ca8013b5f3a -->

## Fixed

- Fixed slow validation of a form request that does not validate in `RuleSet` first. Its required `->enum()` fields now use the fast checks. A field with an `->excludeUnless()` or `->excludeIf()` rule now uses them when the condition keeps the field. In a local run on a request with 250 items, the time went from 46 ms to 7 ms.
- Fixed excluded data in `validated()` when a rule or an extension called `getRules()` on the validator during validation.
- A rule that reads the rules through the validator during validation now gets the rules of every field, also of a field that passed its fast check. `hasRule()` and `getRulesWithoutPlaceholders()` give the same results. One difference stays: a child of an excluded field is still in these rules, where Laravel removes it when it reaches the child.

## Docs

- The performance page now covers the enum fast check outside `RuleSet`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.55.1...1.55.2

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.55.1 - 2026-12-14

<!-- verified-sha: b6647c6e87ac6db8a3f9e1bcab0e14ba4b779efa -->

## Fixed

- Fixed slow validation of fields with `->enum()` in `RuleSet`. Each item with Laravel's enum rule went through a Laravel validator. These fields now use the fast checks, as `->in()` does. In a local run on 2,000 items, the time went from 96 ms to 0.9 ms.
- Fixed a custom validator extension, or a validator-aware rule object, that reads the rules of other fields in `RuleSet`. For an item that passed its fast checks, such a rule did not see the rules of the other fields. Laravel now gets all the rules of that item, as it does in a plain Laravel validator.

## Docs

- The performance page now covers the enum rule, and the rules that make an item go to Laravel with all its fields.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.55.0...1.55.1

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.55.0 - 2026-12-10

<!-- verified-sha: 502dfa97570052091b9f6f9f1dfc0b65b8d3c2cc -->

## Changed

- Before the validator runs, `getRules()` and `getRulesWithoutPlaceholders()` of `FluentValidator` and of a form request with `HasFluentRules` now give the rules of the fields that `exclude_if` or `exclude_unless` excludes, as in Laravel. Before, they gave only the rules that were left. See the [upgrade guide](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-155-from-154).

## Fixed

- A rule that `sometimes()` or `addRules()` adds to a field that an exclude rule excludes no longer runs, as in Laravel. This applies to `FluentValidator`, to `withValidator()` of a form request with `HasFluentRules`, and to the validator of `RuleSet::check()`.
- `setData()` now validates the new data with the rules of its own items, as in Laravel. Before, new data with fewer items failed on the items it did not have, and the items it added were not validated. This applies to `FluentValidator`, to the validator of a form request with `HasFluentRules`, and to the validators of `RuleSet::check()` and `RuleSet::validate()`, also with a custom resolver.
- Before the run, `setData()` no longer keeps the exclusions of the old data.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.54.0...1.55.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.54.0 - 2026-12-09

<!-- verified-sha: 7fa3049075754a9240553ac539f8422319c36b7c -->

## Changed

- `RuleSet::failOnUnknownFields()` now gives the same errors as `failOnUnknownFields()` of Laravel's form requests. The rules run too, and the errors of unknown fields come after theirs. The message is the `prohibited` line of your validation translations, so custom messages and attribute names no longer apply to it. `password_confirmation` is known when `password` has a rule, `_token` and `_method` are ignored, and for a `Request` only the body is checked. See the [upgrade guide](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md#upgrading-to-154-from-153).

## Fixed

- On Laravel 13, a form request with `HasFluentRules` and Laravel's `failOnUnknownFields()` or `#[FailOnUnknownFields]` rejected the fields of `each()` and `children()` as unknown. When `rules()` returned a `RuleSet`, it threw a `TypeError`.
- With `stopOnFirstFailure()`, fields after the first failure now keep their data and rules, as in Laravel, also when an exclude rule would remove them.
- After a pass, the validator of a form request and of `RuleSet::check()` no longer holds excluded fields in `getData()` and `valid()`.

  **Note:** after a pass with an exclude rule, the first call that reads the data or the rules runs the exclude rules. After a failed `RuleSet`, reading the data runs the rules again, as reading the failed rules already did.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.53.1...1.54.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.53.1 - 2026-12-09

<!-- verified-sha: e192985f7eb77b2e66202b427d87fe7f73e93ca2 -->

## Fixed

- The validator of a failed `RuleSet` now gives Laravel's `failed()`, `invalid()` and `getRules()`. Before, it held only the fields outside the items.
- `check()->validator()` on a passing `RuleSet` now has Laravel's rules and validated data. Before, it was a validator without rules.

  **Note:** after a failure, the first call to `failed()` or `invalid()` runs the rules again. Rule objects, closures and database rules then run a second time.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.53.0...1.53.1

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.53.0 - 2026-12-09

<!-- verified-sha: 67e58b8537553cf1bde484a98854d9938cda0d74 -->

## Changed

- Form requests and `FluentValidator` now validate every field when a parent array goes over its `max:N`, as Laravel does.
- Above `BatchDatabaseChecker::$maxValuesPerGroup`, a batched `exists` or `unique` query now runs once per item, with Laravel's errors.

  **Migration:** a request over a parent `max:N` or the batch limit is now validated in full. To refuse it earlier, limit the request size in middleware.
- `BatchLimitExceededException` is deprecated. The package no longer throws it.
- A `Validator::resolver()` that gives Laravel's validator hooks, messages or other state no longer turns off fast checks.
- String `exists` and `unique` rules on a JSON path column, such as `meta->code`, now run one batched query.

## Fixed

- A batched `exists` or `unique` rule on a JSON path column now gives Laravel's errors on SQLite.
- `RuleSet` no longer puts the batch limit error on its first field.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.52.0...1.53.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.52.0 - 2026-12-09

<!-- verified-sha: c331319294b72835daf6067331ab2025af65f2c1 -->

## Changed

- String `exists` and `unique` rules on wildcard arrays now run one batched query, as rule objects already did.
- `RuleSet` now batches `exists` and `unique` rule objects when a rule such as `distinct` makes it validate all items together.

  **Migration:** above `BatchDatabaseChecker::$maxValuesPerGroup` distinct values, such a rule set now fails with one error on the parent array.
- On Laravel 12, `RuleSet` now excludes many attributes in linear time when it validates all items together.
- `RuleSet` now validates in linear time with a message or attribute name for each item; `FluentValidator` with an attribute name.

## Fixed

- `RuleSet` and form requests now keep what a custom resolver sets on Laravel's validator, such as `after()` hooks or messages.

  **Migration:** with such a resolver, a rule set or form request can now fail where it passed before. It also runs without fast checks, so it is slower.

## Internal

- A test now fails when Laravel adds a validator property, so the nightly run reports it before the release.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.51.1...1.52.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.51.1 - 2026-12-09

<!-- verified-sha: 93bcbdd6c79278b4d18869ef47f23606427c113d -->

## Fixed

- Batched `exists` and `unique` rules now match a boolean like Laravel: `false` matches a stored `0`, `true` a stored `1`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.51.0...1.51.1

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.51.0 - 2026-12-09

<!-- verified-sha: 1e17d16ed8f9a2a63c1c9e7bfb986d335d523f0f -->

## Changed

- Items failing with their own `->message()`, as in `children()` or `each()`, now validate in linear time.
- On Laravel 12, many excluded attributes now validate in linear time.

## Fixed

- `RuleSet` and `FluentRule` objects now use the class of a custom `Validator::resolver()`, so its rules and hooks run.

  **Migration:** with such a resolver, a rule set can now fail where it passed before. It also runs without fast checks, so it is slower.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.50.0...1.51.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.50.0 - 2026-12-09

<!-- verified-sha: a830cf19d48d42f2254ec5cc6d9f3d27fec22820 -->

## Changed

- Form requests without fast-checked rules now also parse each rule string once per worker.
- `setValidator()` on fluent rules now takes `Illuminate\Validation\Validator`, as `ValidatorAwareRule` declares.

## Fixed

- Rules of `Validator::extendImplicit()` now run on absent fields in form requests, and on absent item fields in `RuleSet`, as in Laravel.

  **Migration:** a request that leaves out a field with such a rule can now fail where it passed before. Make sure the rule accepts an absent value where it should.
- Rules of `Validator::extendDependent()` in form requests now resolve `*` in parameters to the item index, as in Laravel.
- Form requests now use the validator class of a custom `Validator::resolver()`, so its rules run, without fast checks.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.49.1...1.50.0

<!-- benchmark-start -->
<!-- benchmark-end -->

## 1.49.1 - 2026-12-01

<!-- verified-sha: 6f9d86d213255e6f27b9844c6b4b560d89d29f77 -->
### Fixed

Messages from a `RuleSet` for fields inside a wildcard item, such as `items.*.mode`, now match native Laravel in these cases:

- A top-level field and an item field have the same name. A bare name such as `requiredWithout('mode')` now shows the top-level name, not the label or path of the item field. A label or message for the top-level field (`mode`, `mode.required`) no longer applies to the item field.
- Translation lines. `validation.custom` and `validation.attributes` lines now match an item field by its full path, as in Laravel: lines for `addresses.*.postcode` and `addresses.1.postcode` now apply, and so do custom lines such as `validation.custom.*.postcode.required`. A line for the short name, such as `validation.custom.postcode.required_if`, no longer applies to `addresses.0.postcode`.
- Messages and labels you pass to `check()` or `validate()` now match an item field by its full path. Keys for a top-level field, such as `mode`, `tags.*` or `*.required`, no longer apply to item fields with the same name.
- A `validation.custom` line for one item with a string key, such as `items.b.name.required`, now applies.

If you relied on a short-name line or message for an item field, key it by the wildcard path instead: `addresses.*.postcode`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.49.0...1.49.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.49.0 - 2026-12-01

<!-- verified-sha: 18b7f107698c466da904cfc7c89d17e77ec436b2 -->
### Added

- `FluentRule::email()->withoutMxRecord()` keeps your `Email::defaults()` setup and turns off only its MX check. Strict RFC, spoof protection and extra rules such as `max:255` stay. Use it where an MX lookup gets in the way, for example on a form that edits existing users. With explicit modes, it removes `dns`.

### Fixed

- The fast check for `not_in` now follows Laravel 12.75 and 13.45, where a value fails when it equals a listed number (`'1.0'` for `not_in:1`), and an array fails when any of its values is listed. On older Laravel versions the check stays as before.

### Changed

- In a `RuleSet`, a bare field name in a wildcard rule now means the top-level field, as in native Laravel. Before, `RuleSet::check()`, `RuleSet::validate()` and `FluentRulesTester` read `requiredIf('mode', 'strict')` inside `each()` as the item's own `mode`. Form requests already read the top-level field since 1.48.1.
  
  **Migration:** to compare with a field of the same item, use the full wildcard path: `requiredIf('items.*.mode', 'strict')`, `after('items.*.starts_at')`.
  
  A bare name inside a Laravel rule object, such as `Rule::date()->before('starts_at')`, still reads the item's field in a `RuleSet`.
  

### Performance

- A form request whose wildcard rules use a bare name in a string rule, such as `required_without:birthdate`, now validates with the faster RuleSet-first path again. Since 1.48.1 it always took the full path.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.6...1.49.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.6 - 2026-12-01

<!-- verified-sha: 2ff8e8cc703bfe424b48cb75fcc2da8df60020a1 -->
### Fixed

- `requiredArrayKeys()` now compiles after the `array` rule, as in a native rule list. Before, a chain with another `required_*` rule put it first, so a value that is not an array reported the `required_array_keys` message instead of the `array` message.
- `presentIf()`, `presentUnless()`, `presentWith()` and `presentWithAll()` now compile in front of the type rule, the same as `present()` and the `required*` rules. With `accepted()` or `declined()` and an absent field, the first error is now the `present_*` message.

### Changed

- `presentIf()` followed by `excludeIf()` now keeps that order. When both conditions match and the field is absent, validation fails with the `present_if` message, as native Laravel does with that rule order. Put `excludeIf()` first to exclude the field instead.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.5...1.48.6

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.5 - 2026-11-30

<!-- verified-sha: 3fb66eea18cceb1da64704ebcc607a766da9acea -->
### Fixed

- Fixed `validated()` and `safe()` in an after hook. They left out fields that passed a fast check, so a hook that read such a field got nothing. In 1.48.4 this affected flat fields; wildcard items were affected before that. The fix applies to `withValidator()`, the `after()` method of a form request and `FluentValidator::after()` (#38).

### Internal

- Raised the StructArmed dev dependency to ^0.22 (#35, #36).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.4...1.48.5

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.4 - 2026-11-26

<!-- verified-sha: fc86b8784ae17c2f97dcbdd20a19cf871990a335 -->
### Fixed

- Fixed wildcard rules under a key with an escaped dot, such as `it\.ems.*`. The items were not validated at all, so data that Laravel rejects passed. All entry points now validate them, as Laravel does.
- Fixed `same`, `gt`, `required_with`, `required_if`, `distinct` and other rules that refer to another field under such a key. They now give the same result as Laravel.
- Fixed a `required_if` or `prohibited_if` error that was lost when an exclude rule after it removed the field. Laravel runs the rules in order and reports the error. The package now does too.

### Docs

- The `FluentValidator` docs now say that `validated()` keeps array keys that no rule validates, and how to leave them out.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.3...1.48.4

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.3 - 2026-11-25

<!-- verified-sha: 1de09a265fbf728dda1800827eefe47192beade9 -->
### Fixed

- Fixed `RuleSet` skipping the items of a parent that failed `max`, `size` or `list`. It now validates them, as Laravel does, so the error bags match.
- Fixed the error order for a rule key that ends in `*`. `RuleSet` now lists the items that hold a non-empty array after the other items, as Laravel does. With `stopOnFirstFailure`, this can change which error comes first.
- Fixed the key order of the data that `RuleSet::check()` and `validate()` return. The top-level keys now follow Laravel's order, and so do the lists where the order can change the result. The fields inside one item still keep the input order.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.2...1.48.3

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.2 - 2026-11-25

<!-- verified-sha: 1dde7593909b9133cd14c4b9c65604ea9e4e6ac7 -->
### Fixed

- Fixed `HasFluentValidationForFilament` dropping the schema rules and attributes of a Filament v4 or v5 component that uses only `InteractsWithSchemas`.
- Fixed `RuleSet` messages naming a wildcard reference such as `items.*.type` as `type` when the item has no such key. They now say `items.0.type`, as Laravel does.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.1...1.48.2

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.1 - 2026-11-25

<!-- verified-sha: 7561000002b32c29bea981b47f8b6648d82d14c5 -->
### Fixed

- Fixed form requests passing a wildcard rule that names a top-level field, such as `same:code` or `required_without:birthdate`, where Laravel fails it. This came in with 1.48.0.
- Fixed the same check missing a rule written as a tuple, such as `['same', 'code']`, or as a rule object, such as `Rule::date()->before('start')`.
- Fixed form requests reading a literal date in a `date_format` rule from an item field with the same name.

### Changed

- A form request now validates on the full path when a wildcard rule names a field without `*`, or holds a custom rule object that Laravel reads as a string or a tuple.
- Corrected the docs and the Boost skills: a FluentRule object without a trait still resolves wildcard references and keeps its label in its own messages.
- Corrected the Filament setup, the conditional modifiers that accept a closure, and the minimum version for `date(message:)` in the Boost skills.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.48.0...1.48.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.48.0 - 2026-11-25

<!-- verified-sha: a619f341ba25f076913e96f688e4a7aed879930a -->
### Changed

- Form requests now validate with `RuleSet` first, up to about 90x faster when the request passes.
- A failing form request takes about 10% longer: it validates again for Laravel's messages.
- Updated the `fluent-validation` Boost skill with the new form request figures.

### Fixed

- Fixed `RuleSet` throwing a `TypeError` for integer rule keys such as `'1'`.
- Fixed date rules reading a resolved date path such as `x.now.from` as a field.
- Fixed `FluentValidator` and form requests missing `declined_if`, `accepted_if` and `required_if` errors on an excluded `boolean` condition field.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.8...1.48.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.8 - 2026-11-25

<!-- verified-sha: 24770d1d03fb6c6e685889a5fe5687730980f6e8 -->
### Changed

- Form requests and `FluentValidator` now build their rules and `validated()` data with less work per attribute.
- Form requests and `FluentValidator` now fast-check flat fields without wildcards.
- Form requests and `FluentValidator` now fast-check comparisons with a field of the same item (`gte:items.*.min`).
- Form requests and `FluentValidator` now fast-check `required_if`, `required_unless`, `prohibited_if` and `prohibited_unless` after an exclude rule.
- A form request with many exclude rules now runs about 40% fewer instructions.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.7...1.47.8

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.7 - 2026-11-24

<!-- verified-sha: dca949ffc0a98456cb56dc898ee182adbc5dc1d1 -->
### Changed

- A form request with `HasFluentRules` now does less work per attribute when it builds its validator. On a conditional import with 100 items and 47 exclude rules, a request takes about 30% less time.
- The speedup figures in the docs are measured again, with a new form request for each call. A form request with `HasFluentRules` is up to about 37x faster than Laravel's validator, and `RuleSet::validate()` is up to about 300x faster.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.6...1.47.7

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.6 - 2026-11-24

<!-- verified-sha: 308f3282a511d7ddaf12c3aaac62b54cabcfc7c2 -->
### Changed

- `RuleSet::expandWildcards()` now returns the keys in Laravel's order. An explicit key, such as `items.1`, keeps its own place before the keys a wildcard adds.
- Validating the same wildcard rules again in one process is faster, for example in an import loop or a queue worker. The package keeps a plan per rule set and reuses it.
- An exclude rule after a rule that can fail, such as `string|exclude_unless:type,a`, now runs in Laravel's own validator. Laravel runs the rules in order, so the `string` error is reported. Put the exclude rule before the type rules, as `FluentRule` does.

### Fixed

- Fixed an explicit key after `items.*`, such as `items.1`, getting the wildcard rules too. In Laravel the explicit rule replaces them.
  
- Fixed `exclude_if:items.*.f,1` on `items.*` alone never excluding the item.
  
- Fixed excluded data and the rules below it in a form request with `HasFluentRules`, in `FluentValidator` and in `RuleSet`:
  
  - An exclude rule below a nested wildcard, such as `items.*.tags.*`, now removes those elements from `validated()`.
  - A top-level exclude rule on `items.0` now skips the rules inside that item, also when another top-level rule fails.
  - An explicit key inside an excluded item no longer stays in `validated()`.
  
- Fixed an explicit key such as `items.1.a` getting the fast check of `items.*.a` instead of its own rule, in a form request and in `FluentValidator`.
  

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.5...1.47.6

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.5 - 2026-11-24

<!-- verified-sha: dd50241e7fe38125be8f52369b7c2d44173c5553 -->
### Changed

- `validate()` and `check()->validated()` now leave out item keys that no rule validates, as Laravel does. Plain `each()` kept them.
  To keep them, call `Validator::includeUnvalidatedArrayKeys()`.
- `each(FluentRule::array()->children([...]))` is fast again. 1.47.4 made it slower on large arrays.
- Made `each()` with a plain scalar rule, and number fields in nested lists, faster to validate.

### Fixed

- Fixed rules below a field that an exclude rule removed still being validated.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.4...1.47.5

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.4 - 2026-11-23

<!-- verified-sha: c8bc1304061ce183cf2b018e79caa5af043e6b22 -->
### Fixed

- Fixed wildcard errors coming in a different order than Laravel's, with and without `stopOnFirstFailure()`.
- Fixed wrong errors and validated data for rule shapes that put rules on an item and on its fields: `items.*` together with `items.*.name`, `items.*.*`, and two rule keys that reach the same field. These shapes now run in Laravel's own validator.
- Fixed a `TypeError` for a wildcard rule with a numeric child key, such as `rows.*.0`.
- Fixed conditional rules that read a `boolean` field after an exclude rule removed it. They now convert the value as Laravel does.
- Fixed an oversized array being validated item by item when the parent's `max` rule was inside `Rule::when()`, or written with a space or a capital letter.

### Changed

- `each(FluentRule::array()->children([...]))` now runs in Laravel's own validator, which is slower on large arrays.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.3...1.47.4

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.3 - 2026-11-23

<!-- verified-sha: c061542ec5ff33bce5c99b7a80bfc354ebf5eb11 -->
### Changed

- Made validation of large wildcard arrays faster when many items fail or share conditional rule outcomes.

### Fixed

- Fixed wildcard items with float values that differ only after the 14th digit sharing one `required_if` result.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.2...1.47.3

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.2 - 2026-11-22

<!-- verified-sha: 386dc2840d1bdebca78cd337b619b3ee03acbc92 -->
### Changed

- Made `FluentRule` objects under wildcard keys in Laravel's own validator faster when their values pass.
- Made `HasFluentRules` form requests faster on large wildcard arrays.

### Fixed

- Fixed wildcard rules skipping a data key that contains `*`, such as `c*d`, so invalid values passed.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.1...1.47.2

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.1 - 2026-11-21

<!-- verified-sha: 5c40c62ce987224871c684cf93b8c65d54c75aa8 -->
### Changed

- Made `RuleSet::validate()` faster for `exclude_if` and `exclude_unless` conditions on a field below a nested wildcard.
- Made `RuleSet::validate()` faster at leaving excluded `each()` fields out of the validated data.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.47.0...1.47.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.47.0 - 2026-11-20

<!-- verified-sha: 6d8098fd98def645473253610abca2c381b4f06d -->
### Changed

- `enum()` now takes only a `BackedEnum` class in its PHPStan type.

### Fixed

- `RuleSet::validate()` now leaves `each()` fields excluded by `exclude_if` or `exclude_unless` out of the validated data.
- `exclude_if` and `exclude_unless` conditions on a field below a nested wildcard now match Laravel.
- `prepare()` now resolves `*` in dependent rules, so `Validator::make()` and Livewire check the right field.
- An invalid value under a data key with a dot, such as `'2.5'`, now fails a wildcard rule.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.46.0...1.47.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.46.0 - 2026-11-20

<!-- verified-sha: 6325d63c24496637fb699bac83e40643f80cb97e -->
### Changed

- `RuleSet::validate()` and `check()` now fast-check more wildcard items without Laravel's validator:
  
  - an item field with a fluent `excludeIf()` or `excludeUnless()` that the item keeps;
  - a rule under `children()` inside `each()`, such as `answers.*.action.type`.
  
- `prohibited` with other value rules, such as `nullable|prohibited|array|max:20`, is now fast-checked.
  

### Fixed

- A fast-checked `required` rule now fails a string of only whitespace, as Laravel does.
- A fast-checked `not_in` rule now fails an explicit `null` when the list holds an empty string, as Laravel does.
- `exclude_if` and `exclude_unless` on wildcard items now compare numbers as Laravel does, so `'01'` matches `1`.
- An `exclude_if` or `exclude_unless` rule without a value now throws, as in Laravel.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.45.2...1.46.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.45.2 - 2026-11-19

<!-- verified-sha: 5cdf687faf1ed3178a7442d58b8ed5a97b217ffa -->
### Fixed

- `RuleSet::expandWildcards()` and `prepare()` now merge the rules of a path that an explicit key and a wildcard both match, as Laravel does.
- `RuleSet::validate()` now leaves out an item field that an explicit rule such as `items.0.secret => 'exclude'` excludes.
- A form request with `HasFluentRules` no longer throws a `TypeError` for a top-level `'*'` rule with `children()` on a list body.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.45.1...1.45.2

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.45.1 - 2026-11-19

<!-- verified-sha: 9dd7d31548369caff1e2791d2b9d755c8373ba82 -->
### Fixed

- `RuleSet::validate()`, `check()` and `safe()` now return wildcard data when no rule covers the parent, such as `['items.*.name' => 'required']`. Before, they returned no `items`.
- `FluentRule::password()` and `FluentRule::email()` now run `excludeIf()`, `requiredIf()` and `prohibitedIf()` with a closure or bool before the password or email check. An excluded field no longer fails that check.
- A rule passed straight to `Validator::make()` now runs a closure or bool `requiredIf()` or `prohibitedIf()` first, as `HasFluentRules` does. The error order can change, and with `bail()` the error itself.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.45.0...1.45.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.45.0 - 2026-11-19

<!-- verified-sha: a5bc11ac137c1659d6e8a5d3db4b78a4bf96251d -->
### Added

- Added `different()` and `notIn()` to `FluentRule::password()`. Both take an optional message.
- `notIn()` reports its error before the `Password` rule, as `string()->notIn()->rule(Password::default())` does.

### Internal

- The changelog workflow now runs on PHP 8.5, and `CHANGELOG.md` got the missing 1.44.0 entry.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.44.0...1.45.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.44.0 - 2026-11-19

<!-- verified-sha: c70b6cd342e4ad59b011132a60ae71f37bf08571 -->
### Changed

- `RuleSet::check()` and `RuleSet::validate()` now name each item field by its full path in error messages, as Laravel and form requests with `HasFluentRules` do: "The items.0.name field is required." instead of "The name field is required.". A field that a rule refers to gets the full path too, such as "after items.0.start". A label such as `FluentRule::string('Name')` still replaces the name. Tests that assert the old message text need an update.

### Fixed

- Messages and attribute names passed to `RuleSet::check()` or `RuleSet::validate()` with a wildcard key, such as `items.*.name.required`, now apply to each item. A key for one item, such as `items.0.name`, also works.
- `validated()` in a plain `Validator::make()` or `$request->validate()` now leaves out the keys under `each()` and `children()` that no rule validates, as Laravel does by default. Before, it returned the whole array, unvalidated keys included.
- Rule objects under a wildcard now validate data keys that contain a dot or an asterisk, such as `['items' => ['a.b' => [...]]]`. Before, they could report a false `required` error or skip the item.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.43.0...1.44.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.43.0 - 2026-11-19

<!-- verified-sha: 7c9eab9798ac0a8687b0c2f6da5d78ef3ced7b2e -->
### Added

- `nullableInteger($key, $default = null)` on the input that `safe()` returns. It gives what `integer()` gives for a filled field, and the default for a blank one, so you no longer need a `filled()` check around `integer()`, which returns `0` for a blank field. The return type is `int` when the default is an `int`.

```php
$safe->nullableInteger('rank');     // 3, or null when the field is blank
$safe->nullableInteger('rank', 0);  // 0 when the field is blank
```
### Fixed

- Rule objects under a wildcard key in a plain `Validator::make()`, such as the output of `RuleSet::toArray()`, now validate in linear time. Each item parsed the full input again, so 4000 items under three rules took 21.5 s. The same input now takes 0.54 s.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.42.0...1.43.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.42.0 - 2026-11-19

<!-- verified-sha: ee4ad09c71871bdab35816d5c3af7f5434cdba61 -->
### Changed

- `FluentRule::email()` now checks the email format before `max()` and the other constraints. `FluentRule::email()->required()->max(255)` compiles to `required|string|email|max:255`, which matches Laravel's own rules and the other typed builders. Before, it compiled to `required|string|max:255|email`.
  
  Validation results do not change. When an address fails both checks, the email error now comes first, so `$errors->first('email')` shows "must be a valid email address" instead of the length error. With `bail()`, the email error now stops validation. Tests that assert the first error of such a field may need an update.
  

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.41.1...1.42.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.41.1 - 2026-11-19

<!-- verified-sha: 5839266bb5c8efea64786cda68c4ef7e638e8e84 -->
### Fixed

- `nullableString($key, $default)` is now typed `string` when `$default` is a string, and `?string` otherwise. Before, PHPStan saw `?string` in both cases, so passing the result to a `string` parameter failed analysis.
- Rule objects under a wildcard in a plain `Validator::make()` now behave like native string rules:
  - A `children()` field keeps its raw name in messages: `The 0.sort_order field is required.`, not `The 0.sort order field is required.`
  - A `*` reference in a `children()` rule resolves under a top-level `*`, for example `after('*.start_date')`.
  - `distinct` compares a field across the items, as native rules do. Before, a rule object under a top-level `*`, or a `children()` field, could miss a duplicate.
  - A formatter set with `setImplicitAttributesFormatter()` now also applies to `children()` fields.
  - A reference such as `after('groups.*.rows.*.start')` in `each()` inside `children()` no longer throws `ValueError: The arguments array must contain 2 items, 1 given`. It threw on valid data too.
  

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.41.0...1.41.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.41.0 - 2026-11-18

<!-- verified-sha: da8ebfc32f61d8ce485a5197c82f483da1fba512 -->
### Added

- `nullableString($key, $default = null)` on the input that `safe()` returns, from `RuleSet::check()` and from a form request that uses `HasFluentRules`. It returns the value as a plain `?string`, so you no longer need `input()` plus `is_string()`. Laravel's `string()` wraps `null` in a `Stringable` instead.

```php
$safe = $request->safe();

$safe->nullableString('nickname');          // 'Johnny', or null
$safe->nullableString('nickname', 'guest'); // 'guest' when the field is empty
```
A missing key, `null`, `''` and a whitespace-only string all count as no value, the same as `filled()`. Numbers are cast to strings. Any other value gives the default.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.40.2...1.41.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.40.2 - 2026-11-17

<!-- verified-sha: 31cad8ae0af3a01767340ef422bcfc521e9dfa37 -->
### Fixed

- Fixed wildcard sibling references in rule objects passed to a plain `Validator::make()`, including the output of `RuleSet::toArray()`. A rule such as `FluentRule::date()->after('events.*.start_date')` under `events.*.end_date` did not replace the `*` with the index of the current item, so valid data failed. It now resolves the reference as Laravel does for string rules.

### Other

- The benchmark section below now also shows instruction counts from [Tally](https://github.com/phpstan/tally), next to the count for the same rules in Laravel's own validator.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.40.1...1.40.2

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.40.1 - 2026-11-17

<!-- verified-sha: 1298b7ab1093ac968a1dba806c0e7a486df2ffd8 -->
### Fixed

- Fixed `in_array` inside `each()` on `RuleSet::validate()` and `check()`. The rule looked for its values inside the current item only, so every item failed, even with valid data. It now reads its path from the full input, as Laravel does.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.40.0...1.40.1

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.40.0 - 2026-11-16

<!-- verified-sha: bb6f7ec9858acb3a7be1715e5aef72eb5e7ad4a2 -->
### Added

- Added `file()` and `files()` to the input that `safe()` returns, on `RuleSet::check()` results and on `HasFluentRules` form requests. `file()` also works on Laravel versions before 13.3, and `files()` returns a list of the uploaded files under a key.

### Internal

- Added Tally benchmarks that check the instruction count and growth of validation in CI.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.39.0...1.40.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.39.0 - 2026-11-16

<!-- verified-sha: 6311ec44d23ec03076ea7822618d59073e86e122 -->
### Changed

- `RuleSet` now fast-checks array-form rules, dotted fields, and decimal and integer size bounds.
- `RuleSet` now fast-checks fields that mix rule strings with plain `ValidationRule` objects.
- `RuleSet` now fast-checks top-level rules next to wildcard groups.
- A failing `RuleSet` item now sends only its failed fields, and the fields they name, to Laravel.
- A passing `RuleSet::check()` result now builds its validator on first use.
- `HasFluentRules` form requests now fast-check array rules and array values, and parse plain string rules once.
- `Validated` is no longer `readonly`, and its constructor also accepts a closure that returns the validator.

### Fixed

- Fixed `RuleSet` missing errors for references to top-level fields inside `each()`, such as `after('order_date')`.
- Fixed `RuleSet` mishandling wildcard field references in pipe-string rules, such as `required_if:items.*.type,a`.
- Fixed `RuleSet` and form requests comparing dates without the referenced field's `date_format`.
- Fixed wildcard `date` rules passing strings such as `now` that hold no calendar date.
- Fixed wildcard `digits` rules passing `true`, and `digits_between` passing it on Laravel 13.
- Fixed wildcard `min` rules passing values below a decimal bound such as `0.01`.
- Fixed wildcard `array|not_in` rules passing an empty array.
- Fixed wildcard `string|numeric|max` rules comparing the string length where Laravel compares the number.
- Fixed wildcard `date_format` rules with a literal date comparison checking only the format.
- Fixed wildcard `required_if:flag,true` missing a `boolean` flag sent as `'1'`.
- Fixed `RuleSet` passing a date comparison against an empty sibling field.
- Fixed form requests passing a missing value under a `required_if` or `required_unless` tuple next to an `exclude_*` tuple.

### Internal

- Added differential tests that compare `RuleSet` and form request results with native validation.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.38.0...1.39.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.38.0 - 2026-11-13

<!-- verified-sha: 4b7b18d3d5a73582e86edc5df74328b16bf413ad -->
### Changed

- Batched `exists` and `unique` rules now get their own query for each distinct set of `where()` clauses, connection and ignored id.
- The `BatchDatabaseChecker::$maxValuesPerGroup` cap now counts the distinct values of all fields that share one query.
- Rules with a repeated `where()` column, or a literal `NULL`, `NOT_NULL` or `!` value on newer Laravel, now validate per item.
- An array-valued `exists` field now uses Laravel's own presence verifier.
- `BatchDatabaseChecker::fetchExisting()` and `fetchTaken()` now return the matched input values, not the stored values.
- Deprecated `PrecomputedPresenceVerifier::addLookup()`. It will be removed in the next major release.
- The `fluent-validation-migrate-messages` skill now runs a FormRequest's tests with the project's own test runner (#29).

### Fixed

- Fixed batched rules ignoring `whereNull()` and `withoutTrashed()` on Laravel releases after v13.42.0 and v12.72.0 (#30).
- Fixed batched rules with different `where()` clauses, connections or ignored ids reading each other's results.
- Fixed plain fields and `withValidator()` rules reading batched results meant for another rule on the same column.
- Fixed two fields with the same batched rule in one `each()` checking only the last field's values.
- Fixed batched lookups differing from Laravel on case-insensitive collations and integer columns.

### Internal

- Updated the `boundwize/structarmed` dev requirement (#31).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.37.0...1.38.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.37.0 - 2026-11-11

<!-- verified-sha: dfb268f522905b1f52f85eec525dea6fdaffe527 -->
### Added

- Added `FluentRule::boolean()->allowWords()`. It also accepts `'true'`, `'false'`, `'yes'`, `'no'`, `'on'` and `'off'`, the values Laravel's `accepted` and `declined` rules accept. The match is case-sensitive. Read the value back with `$request->safe()->boolean('field')`.
- A field with `allowWords()` gets no fast check, the same as `exists()`. The rule reference lists how custom messages and conditional rules differ from the plain `boolean` rule.

### Changed

- The `accepted` and `declined` hints for the untyped builder now point at `allowWords()`.
- The closure parameter of `requiredUnless()`, `excludeUnless()` and `prohibitedUnless()` is now documented as `Closure(): bool`.

### Internal

- Fixed the PHPStan findings from larastan 3.14.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.36.0...1.37.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.36.0 - 2026-10-28

<!-- verified-sha: c27cb91c13803744646935222582d47522be591b -->
### Added

- Added a `TValidated` PHPStan generic to `RuleSet` and `Validated`; it defaults to `array<string, mixed>` (#24).
- `validate()` and `check()->validated()` carry a narrowed shape when a PHPStan extension infers one from the rules.
- `field()`, `merge()`, `only()`, `except()`, `put()` and the `modify*()` methods reset the shape to the default.

### Internal

- Added StructArmed architecture checks to the QA pipeline (#23).
- Raised the dev floor to larastan 3.12.1 and fixed the new PHPStan findings.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.35.0...1.36.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.35.0 - 2026-10-04

<!-- verified-sha: 69f0dc7589e0c2887530d13a998a16ca34386dcf -->
### Added

- Added `distinct()` and `inArray()` to `FluentRule::field()` and `FluentRule::enum()` (#22). Thanks @jeshtan.
- Added `distinct()` and `inArray()` to `FluentRule::email()` and `FluentRule::date()`.
- Added `confirmed()` to `FluentRule::date()`.
- Added `inArrayKeys(...$keys)` to `FluentRule::array()` and `FluentRule::field()`.

### Changed

- Deprecated `inArrayKeys()` on `string()` and `numeric()`, where it always fails. Use `array()->inArrayKeys()` instead.

### Internal

- Pinned Rector's Laravel rules to the supported Laravel 12 floor.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.34.0...1.35.0

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.34.0 - 2026-09-16

<!-- verified-sha: 6b69088886d37c8681ba820337027602885bed21 -->
The bare `url` rule accepts any scheme Laravel considers valid, `ftp://` included.
`httpUrl()` restricts a field to `http` and `https` without dropping to the
`->rule()` escape hatch.

#### Added

- **`httpUrl()`.** Emits `url:http,https`. Available as `FluentRule::string()->httpUrl()`,
  as the top-level shortcut `FluentRule::httpUrl()`, and on the schema builder as
  `$rules->httpUrl()`. It takes the same optional `$label` and `message:` arguments as
  the other format rules, and its custom message binds to the `url` key.
  
  It is a separate method rather than a protocol argument on `url()`, because adding a
  parameter there would change how an existing `->url('Custom message')` call behaves.
  
  Note that `url:http,https` is not fast-checkable, so a field using `httpUrl()` takes
  the standard validation path where a bare `url()` can take the fast one.
  

#### Changed

- **The documentation moved to a site.** The reference that used to live in the README is
  now at [sandermuller.github.io/laravel-fluent-validation](https://sandermuller.github.io/laravel-fluent-validation),
  and the README links to it. The `fluent-validation` skill references shipped with the
  package list `httpUrl()` alongside the other format rules.

<!-- benchmark-start -->
<!-- benchmark-end -->
### What's Changed

* chore(deps): bump actions/upload-artifact from 4 to 7 by @dependabot[bot] in https://github.com/SanderMuller/laravel-fluent-validation/pull/21

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.33.0...1.34.0

## 1.33.0 - 2026-07-16

<!-- verified-sha: ac42caa4994a6693df4cb4f2e6558d8e9da1a94a -->
A request that defines only `schema()` can now call `->rules()` and get the rules
the builder produced, so tooling or interop that expects a `rules()` method works
with schema-only requests.

#### Added

- **`rules()` on schema-only requests.** `HasFluentRules` now declares a `rules()`
  method that returns `schema()`'s output (the raw field map) when a request has
  not defined its own `rules()`. It works whether the request was resolved through
  the container or instantiated directly. A `rules()` you define yourself still
  takes precedence — the validator detects a consumer-declared `rules()` and only
  then treats it as a rule source, so the fallback never merges with itself.

#### Upgrading

- `HasFluentRules` now declares `public function rules(): array|RuleSet`. A `rules()`
  you define must be compatible with that signature: `public`, returning `array` or
  `RuleSet` (Laravel's scaffolded `rules(): array` already is). Untyped or
  non-public `rules()` methods need a small adjustment — see
  [UPGRADING.md](UPGRADING.md).

<!-- benchmark-start -->
<!-- benchmark-end -->
### What's Changed

* chore(deps): bump actions/cache from 5 to 6 by @dependabot[bot] in https://github.com/SanderMuller/laravel-fluent-validation/pull/19

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.32.0...1.33.0

## 1.32.0 - 2026-07-13

<!-- verified-sha: 96135493a1859c96672b11041804ec81b7770c8f -->
A FormRequest that declares both a `schema()` builder and a `rules()` method now
**merges** the two instead of `schema()` silently shadowing `rules()`. This lets an
abstract base request — or a trait — supply shared fields through one method while
each concrete request overrides or extends them through the other, without either
side being quietly dropped.

### Changed

- **`schema()` and `rules()` are merged, not either-or.** When a request declares
  both a `FluentSchema`-typed `schema()` and a `rules()` — anywhere in its class
  hierarchy — their rule sets are combined. On a shared field the more specific
  declaration wins: the deeper class in the hierarchy, or a body definition over a
  trait import, so overriding a base field behaves exactly like a plain method
  override, while non-colliding fields from both layers survive. When both are
  declared on the same class the tie resolves to `schema()`. Detection still keys
  off the `FluentSchema`-typed parameter, so an unrelated `schema()` method is never
  hijacked, and either method may still return a plain array or a `RuleSet`.
  
  This changes behavior only for a request that already declared **both** methods:
  previously `schema()` won outright and `rules()` was ignored; now the two merge,
  with the more specific declaration winning shared fields. A request that declares
  only one of the two is unaffected.
  

<!-- benchmark-start -->
<!-- benchmark-end -->
## 1.31.0 - 2026-07-04

<!-- verified-sha: 6a8e7492e416901dc1b36009309907e0a3d853b6 -->
Two additions this release: the **FluentSchema builder** — an instance-based mirror
of the `FluentRule` factory that lets you drop the `FluentRule::` prefix — and a fifth
automatic optimization, **worker-global memoization of Laravel's rule-string parsing**.
Both are backward-compatible; existing `rules()` methods and call sites are unchanged.

#### Added

- **FluentSchema builder.** Define a `schema(FluentSchema $rules)` method on a form
  request and chain field starters off the injected `$rules` builder instead of
  repeating the `FluentRule::` prefix on every line. When a request defines both
  `schema()` and `rules()`, `schema()` wins — detection keys off the
  `FluentSchema`-typed parameter, so an unrelated `schema()` method is never hijacked.
  For inline use, `RuleSet::define(fn (FluentSchema $rules) => [...])` builds a
  `RuleSet` from the same builder. `FluentSchema` exposes typed delegates for every
  `FluentRule` factory (single source of truth on `FluentRule`) and forwards macros,
  and mirrors the `schema(JsonSchema)` shape Laravel's AI SDK uses for structured
  output.
  
- **`MemoizingValidator`.** A `Validator` subclass that memoizes
  `ValidationRuleParser::parse()` for string rules in a bounded, worker-global static.
  Laravel re-parses each string rule on every internal probe — and, on a validator
  reused across array items, once per item; the memo collapses those repeats to a
  single hash lookup. `OptimizedValidator` now extends it, so the residual slow path
  of the optimized entry points (`HasFluentRules`, `FluentValidator`,
  `RuleSet::validate()`, `HasFluentValidation`) picks it up automatically. Output stays
  byte-identical to Laravel; only string rules are cached. The cache is soft-capped and
  reset on overflow, and holds only rule-string → parse-result pairs (never request
  data), so it stays Octane-safe.
  

#### Performance

- **Per-item slow-rule validation reuses parsed rules across an array.**
  `RuleSet::validate()` and `HasFluentRules` route per-item slow-rule validators
  through `MemoizingValidator`, so a large array whose items fall through to Laravel
  (custom `Rule` objects, cross-field references) parses each rule string once for the
  whole array rather than re-parsing per item. The gain is largest on conditional-heavy
  and slow-rule-heavy payloads; simple fast-checkable arrays are unaffected — they
  already bypass Laravel entirely.
- **Custom validator resolvers are preserved.** When an application registers a custom
  `Validator::resolver()`, the per-item path uses that validator unchanged, so any
  resolver-provided behaviour continues to apply.

#### Internal

- Extracted the factory-state reflection copy shared by the optimized validator paths
  into `ValidatorStateCopier`, and taught it to carry wildcard `implicitAttributes` so
  nested-wildcard expansion metadata pairs with the copied rules.

<!-- benchmark-start -->
<!-- benchmark-end -->
### What's Changed

* chore(deps): bump actions/checkout from 6 to 7 by @dependabot[bot] in https://github.com/SanderMuller/laravel-fluent-validation/pull/18

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.30.1...1.31.0

## 1.30.1 - 2026-06-18

<!-- verified-sha: 7e97746eec6f3d347ed131b4859314760829be62 -->
Closes the gap between the optimized validation paths and native Laravel on
conditional rules, and — most importantly — makes 1.30.0's conditional
pre-evaluation actually reach the fluent `->excludeUnless()` API. All five fixes
are pinned to native Laravel by parity tests. Surfaced from a production
JSON-import use case profiling large conditional wildcard arrays.

### Performance

#### Fluent `->excludeUnless()` / `->excludeIf()` now pre-evaluate

1.30.0 added conditional pre-evaluation but only recognised the array-tuple rule
form (`[['exclude_unless', 'items.*.type', 'chapter'], …]`). The fluent
`->excludeUnless()` API — and any plain string rule — compiles to the string
form (`exclude_unless:items.*.type,chapter`), which the three pre-evaluation
sites skipped, so an `excludeUnless`-heavy ruleset stayed fully expanded and
quadratic. A shared extractor now parses tuple, string, and pipe-joined forms,
so the optimization reaches the idiomatic API and nested `children()` rules
keyed off the parent item's wildcard type. On a 100-item, 20-conditional-field
import this turns a quadratic curve linear.

### Fixed

#### Conditional dependent-value coercion matches native

`exclude_unless`/`exclude_if` (and `required_if`/`required_unless` on the
per-item path) compared the dependent value with a string cast, diverging from
Laravel when the value needed coercion. A shared matcher now reproduces
Laravel's rules: a `null` dependent against `null`, a `boolean`-declared
dependent submitted as the raw string `'0'`/`'1'` against `true`/`false`, and
numeric-string loose matching. Verdicts and the `validated()` payload now match
native across the tuple, string, fluent, and enum-valued forms.

#### `exclude_if` is inactive when its dependent field is absent

Mirroring native Laravel's existence short-circuit, `exclude_if` no longer
excludes a field when the referenced dependent key is missing from the payload
(an explicitly `null` dependent still excludes). Previously a missing dependent
could silently drop a field and suppress its validation.

#### Regex rules containing a pipe survive compilation

A `regex:/^(foo|bar)$/` rule written through the fluent API was corrupted when
the compiled rules were pipe-joined into a single string (Laravel's parser then
split the pattern on its `|`). Compilation now keeps the array form whenever a
rule token contains a literal `|`, so the pattern reaches Laravel intact.

#### Every exclude condition on a field is evaluated

A field carrying more than one `exclude_*` rule had only its first condition
honoured on the per-item path; all of them are now evaluated (the field is
excluded if any fires), matching native. Tuple-form `required_if` /
`required_unless` on a field that also carries an exclude rule are no longer
dropped during exclude reduction.

### Internal

- Extracted two shared collaborators — `ConditionalValueMatcher` (Laravel-parity
  dependent-value coercion) and `ExcludeConditionExtractor` (tuple/string form
  recognition) — so `preExcludeRules`, `ConditionalEvaluationPhase`, and
  `ItemRuleCompiler` evaluate conditionals identically.
- Added parity regression tests covering the coercion grid, string-form pruning
  (flat, nested children, enum values), regex-with-pipe, the existence guard,
  and multi-condition / required-tuple survival.

<!-- benchmark-start -->
<!-- benchmark-end -->
**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.30.0...1.30.1

## 1.30.0 - 2026-06-18

<!-- verified-sha: 71f09e7b4bd3a75c5b6774da80d3aa2527b03ef1 -->
`FluentValidator` now carries the same optimizations as the other entry points,
and conditional rules written as fluent objects against a wildcard sibling path
now match native Laravel. Both surfaced from a production JSON-import use case
validating large conditional wildcard arrays.

### Performance

#### `FluentValidator` is now O(n) on conditional wildcard arrays

`FluentValidator` previously only applied O(n) wildcard expansion and then
handed the fully-expanded rules to a plain `Illuminate\Validation\Validator`,
which re-resolved `exclude_unless`/`exclude_if` itself — quadratic on large
arrays. It now extends `OptimizedValidator` and shares the full optimized
preparation with `HasFluentRules` and `RuleSet::validate()`: pre-evaluation of
conditional rules, fast-check closures, and batched `exists`/`unique` queries
(one `whereIn` instead of one query per row).

On a conditional-heavy import the difference is an order of magnitude — what was
super-linear is now linear, on par with `RuleSet::validate()`. This also makes
the README's "four optimizations" description accurate for `FluentValidator`,
which previously only received the first.

**Behaviour note:** `FluentValidator`'s parent changed from `Validator` to
`OptimizedValidator` (itself a `Validator` subclass, so the public API is
unchanged). Validation verdicts move toward native parity; if a subclass
overrode `passes()` or depended on the plain validator's internal flow, review
it on upgrade.

### Fixed

#### Object-form conditional rules with a wildcard dependent path

A conditional rule written as a `FluentRule` object whose dependent path is the
full wildcard sibling — e.g.
`FluentRule::field()->requiredUnless('items.*.type', 'pause')` — was
mis-evaluated in the per-item path: the `items.*.` prefix was only stripped for
array- and string-form rules, so the object form kept the wildcard and the
reducer's lookup missed. Object and array forms now behave identically and match
native Laravel. Custom labels and messages on the object are preserved.

#### `exclude_*` parity for coerced and associative-key dependents

The conditional pre-evaluation compared the dependent value with a plain string
match, which diverged from Laravel for values needing coercion. `exclude_unless`
/ `exclude_if` against a `null`, boolean, or non-scalar dependent — and against
an associative (non-numeric) wildcard key — are now deferred to the validator
and evaluated authoritatively, so verdicts and the `validated()` payload match
native. Wildcard dependent paths also resolve to the key at the matching path
position, so associative parents (`items.foo.type`) are no longer back-filled
from an unrelated numeric descendant.

### Internal

- Extracted the shared optimized-validation preparation into a single
  `PreparesOptimizedRules` trait used by both `HasFluentRules` and
  `FluentValidator`, so the two entry points cannot drift.
- Conditional pre-evaluation now returns an explicit three-state verdict
  (exclude / not-excluded / defer); deferred attributes are left intact for the
  validator rather than fast-checked away.
- Added parity regression tests covering object-form wildcard conditionals, the
  coercion/associative `exclude_*` cases, batched-DB query counts, and a
  `FluentValidator` conditional-import benchmark.

<!-- benchmark-start -->
<!-- benchmark-end -->
**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.29.0...1.30.0

## 1.29.0 - 2026-06-14

<!-- verified-sha: 343dc5bcb219d2a34c775f1d1a3d401cec2a9d73 -->
Turns a silent validation bypass into a loud, actionable error. A wildcard rule
key written incorrectly used to apply *no* validation and let invalid data
through unnoticed; it now fails fast with a corrective hint.

### Behaviour change

#### Malformed wildcard rule keys now throw instead of being silently skipped

A wildcard rule key must contain a `.*` segment (e.g. `items.*.name`, or
`items.*` for a scalar list). A key with a `*` outside a `.*` segment — the typo
`items*` (missing the dot), or a root-level `*` / `*.foo` — previously computed an
empty parent internally and was dropped before validation ran. The rule applied
nothing and invalid data passed silently.

Such keys now throw `InvalidArgumentException` with a corrective hint:

```
Malformed wildcard rule key [items*]: a wildcard segment must be written as '.*'
(e.g. 'items.*.name'). Did you mean 'items.*'?
```
This matches the package's existing fail-fast on malformed array-rule keys.

**Impact:** correctly-formed rules (`items.*.name`, `items.*`, `addresses.*.postcode`,
…) are unaffected — verdicts are identical. Only a previously-malformed key, which
was silently doing nothing, now surfaces as an error. If you hit this on upgrade,
it has been masking a rule that never ran: fix the key to use `.*`. Root-level
wildcards (`*`, `*.foo`) are not supported — nest rules under a named key
(`field.*`).

### Internal

- Added characterization/regression tests pinning the behaviour of each wildcard
  key shape.

<!-- benchmark-start -->
<!-- benchmark-end -->
**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.28.1...1.29.0

## 1.28.1 - 2026-06-14

<!-- verified-sha: a1c5df02580d5ee2562517f7e549efc9ceb27101 -->
A performance patch for conditional wildcard validation. No runtime behaviour or
public API changed — validation verdicts are identical; the conditional path just
does less redundant work per item.

### Performance

#### Memoized fast-check compilation on the sibling-conditional path

When a wildcard array carries sibling-dependent conditionals — `required_if`,
`required_with`, and the presence/value conditionals — each item can reduce to a
different effective rule set, so that path could not use the existing dispatch
cache and rebuilt its compiled fast-check closures for every single item. In the
common case where many items reduce to the *same* rule set (e.g. most rows take
the same conditional branch), that work was repeated needlessly.

These compiled fast-checks are now memoized per distinct reduced rule set, keyed
by the same content-sensitive key the per-item validator cache already uses. The
reduction itself still runs per item (it depends on each item's data); only the
fast-check assembly is reused. Larger arrays with repeated conditional shapes do
proportionally less compilation work.

The change is internal to the validation engine. Verdicts are unchanged, covered
by the existing conditional/parity suites plus dedicated cache-correctness tests.

### Internal

- Added an `UPGRADING.md` upgrade guide at the repository root (documents the 1.28
  Laravel 11 support drop). It is a GitHub-facing document and is not part of the
  distributed package.

<!-- benchmark-start -->
<!-- benchmark-end -->
**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.28.0...1.28.1

## 1.28.0 - 2026-06-13

<!-- verified-sha: 17cf97636660f8a6abc65b8ec1d73a53226cc29e -->
Drops Laravel 11 from the supported matrix and moves the package's AI-authoring dev tooling onto the boost `1.x` line. No runtime code or public API changed — the only consumer-facing effect is the narrowed framework constraint.

### What changed

#### Laravel 11 support dropped

Every Laravel 11 release (`v11.0.0` through `v11.54.0`) is now flagged by Packagist security advisories, and there is no advisory-free patch in the `11.x` line. Composer's advisory policy refuses to install any of them, so the package could no longer be resolved or tested against Laravel 11.

The supported framework constraint narrows accordingly:

```
illuminate/*: ^11.0||^12.0||^13.0  ->  ^12.0||^13.0
```
The CI matrix drops its Laravel 11 legs (and the `orchestra/testbench ^9.0` requirement that only existed to test them); Laravel 12 and 13 remain, across PHP 8.2 / 8.3 / 8.4 on Ubuntu and Windows.

#### AI-authoring tooling moved to boost 1.x

The package's `require-dev` boost stack moved to the `1.0` line — `sandermuller/package-boost-laravel ^1.0` (pulling `boost-core 1.x` + `package-boost-php 1.x`) and `sandermuller/boost-skills ^2.5`. The `.config/boost.php` config was updated to the array-argument builder API that boost-core `0.20+` requires. These are developer-only dependencies; they are not installed by consumers and do not affect the package at runtime.

### Compatibility

- PHP 8.2 / 8.3 / 8.4
- Laravel 12 / 13 (prefer-lowest + prefer-stable)
- ubuntu-latest + windows-latest

No runtime code touched. No public-API change. No new runtime dependencies.

### Upgrading

Drop-in for anyone already on Laravel 12 or 13: `composer update sandermuller/laravel-fluent-validation`.

Projects still on Laravel 11 must upgrade to Laravel 12+ to take this release. Laravel 11 is past security support and its releases are advisory-blocked; staying on it is not a secure option regardless of this package.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.27.3...1.28.0

## 1.27.3 - 2026-06-02

<!-- verified-sha: db314676416304edcbd9e569d05108f884db5c26 -->
Patch fix: the always-on FluentRule guideline never reached consumers' AI tooling because the wrong file extension made boost-core skip it.

### What changed

#### Core guideline renamed `core.blade.php` → `core.md`

The package ships an always-on guideline (`FluentRule Validation`) that boost-core renders into a consumer's `CLAUDE.md` / `AGENTS.md` when they allowlist this package. It carried the standing guidance — FormRequests must use `HasFluentRules`, the `FluentRule::` type list, "don't wrap conditional modifiers in `Rule::`".

The file was plain markdown — zero Blade directives, zero render-time tokens — but its `.blade.php` extension made boost-core route it through a renderer that no normal consumer registers. Every consumer's `boost sync` skipped it:

```
⚠ guideline `core.blade.php` skipped — no renderer registered for its extension.
```
So the standing guidance never landed in `CLAUDE.md` / `AGENTS.md`; contributors only got it on-demand via the `fluent-validation*` skills, not as always-on context.

Fix: renamed the file to `core.md`. boost-core renders `.md` guidelines natively, so the body now reaches every allowlisting consumer with no `withSkillRenderers()` registration required. No content change.

Surfaced during a downstream consumer audit of synced AI assets.

### Upgrading

Drop-in. `composer update sandermuller/laravel-fluent-validation`, then re-run `vendor/bin/boost sync`; the guideline now renders without the skip warning.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.27.2...1.27.3

## 1.27.2 - 2026-06-02

<!-- verified-sha: d17504911517456ec7f42b00f637bd93bba20cdc -->
Patch fix: conditional-required and presence modifiers combined with `nullable()` were silently dropped when a `FluentRule` self-validates.

### What changed

#### `nullable()` no longer drops conditional-required / presence modifiers in self-validation

When a `FluentRule` is used as a standalone `ValidationRule` — inline `$request->validate([...])` or `Validator::make()` without the `HasFluentRules` trait — it self-validates through `SelfValidates`. `isNullable()` skipped validation for a null or absent value whenever `nullable` was present and the literal `required` string was absent from the rule's constraints.

Conditional-required and presence modifiers never emit that literal `required` string — they compile to `required_*` constraint strings, or to `RequiredIf` / `RequiredUnless` objects when built from a closure or bool. So the guard silently dropped the requirement on a null or missing value:

```php
// $enabled = true; the field is omitted or null
FluentRule::email()->requiredIf($enabled)->nullable()
// before: passed — requirement dropped          ❌
// after:  fails, matching native Laravel         ✅
```
This diverged from both native Laravel (`['nullable', Rule::requiredIf(true)]`) and the compiled `HasFluentRules` path, which were already correct — so the gap only surfaced when a `FluentRule` validated in isolation.

Fix: `isNullable()` now short-circuits only when the chain carries no presence-forcing modifier. The presence-forcing set is:

- **required** — `required`, the string conditionals (`requiredIf` / `requiredUnless` / `requiredWith` / `requiredWithout` and their `_all` / `_if_accepted` / `_if_declined` variants), and the `RequiredIf` / `RequiredUnless` objects.
- **filled**
- **present** — `present` / `presentIf` / `presentUnless` / `presentWith` / `presentWithAll`
- **missing** — `missing` / `missingIf` / `missingUnless` / `missingWith` / `missingWithAll`

Detection matches exact rule names, so `required_array_keys` (an array-content rule, not a presence requirement) is correctly excluded. `prohibited*` and `exclude*` remain short-circuitable — they are satisfied by a null/empty value, which already matched native Laravel.

A second, related gap is closed in the same path: a `nullable` array no longer short-circuits when it carries nested `each()` / `children()` rules. A required child under a null parent is now enforced like native Laravel (and the compiled path) instead of skipped. Wildcard `each()` still passes on a null parent — it expands to nothing — while fixed `children()` enforce their sub-rules.

Pinned by `tests/RequiredConditionalNullableTest.php`: a parity matrix that asserts every conditional-required and presence family — with `nullable` on and off, across absent / null / empty-string / valid values, plus nested parent-null shapes — behaves identically on the self-validation path, the compiled `HasFluentRules` path, and native Laravel.

No public-API change. No new dependencies. Same compatibility matrix as 1.27.1.

Reported via #15.

### Upgrading

Drop-in. `composer update sandermuller/laravel-fluent-validation`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.27.1...1.27.2

## 1.27.1 - 2026-05-11

### 1.27.1

Patch fix for a silent gap in the parent-`max:N` short-circuit on batched-database validation.

#### What changed

##### `BatchLimitRemap` now populates `Validator::failed()` with the tripped rule

When `each()` carries a batched `exists`/`unique` rule **and** the parent array declares `max:N`, the package short-circuits before any DB query fires (`HasFluentRules::assertParentArraysWithinMax`). The short-circuit throws `BatchLimitExceededException`, and `BatchLimitRemap::toValidationException()` remaps that to `Illuminate\Validation\ValidationException` so callers see the package's standard exception type.

The remap built a synthetic `Validator::make([], [])`, pushed the error message into the bag, but never populated `failedRules`. Net effect:

```php
$caught->validator->errors()->keys();   // ['actions']                      ✅
$caught->validator->errors()->first();  // human-readable message          ✅
$caught->validator->failed();           // []                              ❌
```
`Validator::failed()` returning `[]` meant `FluentRulesTester::failsWith('actions', 'max')` — and any other assertion path that inspects the rule-bag rather than the message bag — couldn't see which rule actually tripped.

The load-bearing detail: the parent-max guard fires **before** the validator is built, so this path never goes through Laravel's normal `Max` rule. Reproducers that drive `Validator::make` directly against the same `FluentRule` chain hit Laravel's own `Max`, which populates `failedRules` correctly — masking the gap for narrow tests.

Fix: the remap now reflects `failedRules` onto the synthetic validator:

- `REASON_PARENT_MAX` → `[$attribute => ['Max' => [(string) $limit]]]`
- `REASON_HARD_CAP` → `[$attribute => ['BatchLimit' => []]]`

Pinned by:

- `tests/BatchValidationGuardsTest.php` — asserts the post-remap `failed()` shape directly
- `tests/Testing/FluentRulesTesterClassTargetsTest.php` + `tests/Fixtures/BailMaxEachFluentFormRequest.php` — guards the `FluentRulesTester::failsWith(..., 'max')` consumer surface

No public-API change. No new dependencies. Same compatibility matrix as 1.27.0.

#### Compatibility

Same matrix as 1.27.0:

- PHP 8.2 / 8.3 / 8.4
- Laravel 11 / 12 / 13 (prefer-lowest + prefer-stable)
- ubuntu-latest + windows-latest

#### Upgrading

Drop-in. `composer update sandermuller/laravel-fluent-validation`.

## 1.27.0 - 2026-05-11

### What changed

#### `dropUnknownFields()` — lenient counterpart to `failOnUnknownFields()`

`RuleSet::failOnUnknownFields()` rejects unknown input keys with a validation error. `dropUnknownFields()` does the opposite: it strips them silently.

```php
$validated = RuleSet::from([
    'name' => FluentRule::string()->required(),
    'meta' => FluentRule::array()->required()->children([
        'type' => FluentRule::string()->required(),
    ]),
])->dropUnknownFields()->validate($request);
// Input:  ['name' => 'John', 'meta' => ['type' => 'admin', 'secret' => 'leak']]
// Output: ['name' => 'John', 'meta' => ['type' => 'admin']]
```
Top-level keys outside the rule set are already excluded from `validated()`; this flag extends the same behavior to nested array shapes declared via `children()`, `each()`, or dotted rule keys. Maps to Laravel's `Validator::$excludeUnvalidatedArrayKeys`, but gives per-`RuleSet` control instead of relying on whatever the host factory's flag happens to be set to — useful when an application has called `Factory::includeUnvalidatedArrayKeys()` globally and a specific call site needs the strict default back.

If both `dropUnknownFields()` and `failOnUnknownFields()` are set on the same rule set, `failOnUnknownFields()` wins — unknown keys trigger a validation error before the drop ever applies. Order is deterministic and pinned by `tests/RuleSetTest.php`.

Wildcard rule sets (anything built with `each()`) take a different path internally: the per-item validators don't see siblings, so they can't strip cross-item unknown keys. When `dropUnknownFields()` is combined with `each()`, the rule set falls back to a single fully-expanded validator so the flag applies uniformly. The fallback is correct but bypasses the batched-database verifier and per-item fast-check optimizations — fine for typical FormRequest payloads, worth knowing if you're stripping unknowns on five-figure-row imports.

#### `validate(Request)` / `check(Request)`

`RuleSet::validate()` and `RuleSet::check()` now accept `array|Illuminate\Http\Request`:

```php
// Before
$validated = RuleSet::from([...])->validate($request->all());

// 1.27
$validated = RuleSet::from([...])->validate($request);
```
When a `Request` is passed, the package calls `$request->all()` once inside a private normalizer at the library boundary, then runs the rest of the pipeline against the array. Functionally identical to the explicit `$request->all()` form — but the unsafe-input read happens inside the package, not in your controller.

The motivation is downstream static-analysis rules that forbid `$request->all()` / `$request->input()` outside `FormRequest` classes — they trip on the explicit form even when the very next call validates the data. With the overload, ad-hoc controller validations stay clean for those rules without forcing a `FormRequest` extraction. For real form requests (auth-gated endpoints, reusable rule sets, anything non-trivial), keep using `HasFluentRules` — the overload is for one-shot ad-hoc validations only.

`check()` accepts the same overload for the errors-as-data path.

#### Drive-by: `stopOnFirstFailure` now propagates through `validateStandard()`

Pre-existing gap. `RuleSet::validateStandard()` — the fully-expanded fallback path — built its validator without applying `->stopOnFirstFailure($this->stopOnFirstFailure)`. The non-wildcard branch and the wildcard top-validator both did; only the fallback didn't.

The bug surfaces any time `validateStandard()` is reached: rules with `distinct`, and — new in 1.27 — rules with `dropUnknownFields()` combined with `each()`. Fix is a single chain call; pinned by `tests/RuleSetTest.php`.

#### `illuminate/http` now declared in `require`

The package references `Illuminate\Http\UploadedFile` from `PresenceConditionalReducer` and (new in 1.27) `Illuminate\Http\Request` from `RuleSet`. Previously the `composer.json` `require` block only listed `illuminate/contracts`, `illuminate/support`, and `illuminate/validation` — none of which transitively guarantee `illuminate/http`. In practice every install ended up with it via `laravel/framework`, but a downstream consumer using only the standalone illuminate components would have hit an undeclared-dependency runtime fail.

`illuminate/http` is now in `require` with the same `^11.0||^12.0||^13.0` constraint as the other illuminate packages. No version change for anyone whose lockfile already pulled it in transitively.

### Upgrading

If your application has called `$factory->includeUnvalidatedArrayKeys()` globally and you previously worked around it with explicit `$validator->excludeUnvalidatedArrayKeys = true;` after `Validator::make`, you can now express that directly on the rule set with `->dropUnknownFields()`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.26.0...1.27.0

## 1.26.0 - 2026-05-10

### What changed

#### Compile-cache for `FastCheckCompiler::compile()`

Repeated FormRequest validations recompile the same pipe-delimited rule strings into the same closures. 1.26 memoizes the result by rule string — first call builds the closure, subsequent calls hit a process-local map.

**Login form benchmark: ~7x → ~12x speedup vs native Laravel.** Wildcard-heavy scenarios already routed through `RuleCacheKey` upstream and don't move on the bench, but the flat-rule FormRequest path (login forms, settings forms, simple CRUD) doubles its relative speedup.

The cache is bounded and Octane-aware:

- **Soft cap of 1024 entries** — apps that build rule strings from runtime values (per-tenant `in:` lists, generated regexes) can't grow the cache without bound on long-lived workers. Above the cap the cache resets; correctness is preserved, only the warm hit-rate momentarily drops.
- **Date-comparison rules are NOT cached.** `CoreValueCompiler::parseDateLiteral` calls `strtotime()` at compile time and bakes the timestamp into the closure. Caching `after:today` / `before:now` / `after_or_equal:tomorrow` / `before_or_equal:+1 week` / `date_equals:today` would freeze the relative timestamp for the lifetime of the Octane worker and silently drift validation after midnight. These rules recompile per-call by design — cheap and correct.

Pinned by `tests/FastCheckCompilerCacheTest.php` (7 cases) covering both the stable-rule reuse contract and the no-reuse contract for the five date-comparison opcodes.

#### Pre-extracted conditional metadata in `OptimizedValidator::passes()`

Phase 2 used to call `evaluateConditionals()` on every attribute in the rules map — scanning each rule list for `exclude_unless` / `exclude_if` tuples even when the attribute had none. For FormRequests with sparse conditionals over many attributes that scan was the dominant per-call cost.

1.26 replaces it with a single up-front pass (`indexConditionalAttrs()`) that builds a flat `[attribute => list<{action, field, values}>]` map, then iterates only attributes that actually have conditionals. The post-eval fast-check branch now runs against pre-parsed tuples instead of re-scanning the rule list.

**FormRequest with conditional rules (100 items × 10 fields, 6 conditional): median 13–16ms → ~10ms (~30% faster).** The benchmark harness scenarios use `RuleSet::validate()` (which routes through `ItemValidator`, not `OptimizedValidator`) so they don't reflect the win — but FormRequest paths in real apps see it directly.

`passes()` itself was decomposed into four helpers (`runFastCheckPhase`, `runConditionalPhase`, `tryFastCheckRemaining`, `finalizeWithoutParent`) to keep cognitive complexity under threshold during the rewrite.

#### Dead-work removal in the fast-check hot path

Three small cleanups in the per-item validation loop. None move the benchmark needle individually (variance dominates), but they match existing intent and avoid pointless work on every call:

- `CoreValueCompiler`: replaced `in_array($value, [null, '', []], true)` with an explicit `===` chain. The adjacent comment already advertised this — the code just hadn't been updated.
- `ItemValidator`: dropped `array_values()` before passing the fast-check map to `passesAllFastChecks`. The collector iterates values via `foreach`, so the rekey was free busywork on every item.
- `ItemErrorCollector`: widened the param type to `iterable` to match.

### What's Changed

* chore(deps-dev): update sandermuller/package-boost requirement from ^0.9.0 to ^0.12.0 by @dependabot[bot] in https://github.com/SanderMuller/laravel-fluent-validation/pull/14

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.25.0...1.26.0

## 1.25.0 - 2026-04-29

### Added

- `FluentRule::integer(strict: true)` — compiles to `numeric|integer:strict`. Strict-mode rejection only honored on Laravel 12.23+; runtime no-op on older versions.
- `FluentRule::date(message:)` and `FluentRule::dateTime(message:)`. Pinned message migrates from `date` → `date_format` automatically when `->format(...)` is called (explicit `messageFor('date_format', ...)` wins).

### Fixed

- Fast-check no longer skipped Laravel for numeric strings under `integer:strict`. `CoreValueCompiler` and `ValueTypePredicates::predicateFor()` now branch on the `integer.strict` flag and emit `is_int($v)` instead of `filter_var(..., FILTER_VALIDATE_INT)`.

### Docs

- README rewrite: lead with FormRequest + `HasFluentRules`, expanded comparison table to all 25 `Rule::` static methods, rule reference rewritten one-concept-per-line, labels CAUTION callout, troubleshooting tightened, Rector/PHPStan companion sections trimmed.
- `migration-patterns.md` adds `integer:strict` row.

### Contributors

- @raphaelstolt: dist export-ignores (#13).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.24.0...1.25.0

## 1.24.0 - 2026-04-24

### Added

- `RuleSet::modifyEach(string $field, array $rules)` — sugar over `ArrayRule::mergeEachRules()`.
- `RuleSet::modifyChildren(string $field, array $rules)` — sugar over `FieldRule::mergeChildRules()` (`FieldRule`-only).
- `ArrayRule::getEachKeyedRules(): ?array<string, ValidationRule>`.
- `ArrayRule::getEachListRule(): ?ValidationRule`.

### Deprecated

- `ArrayRule::getEachRules()` — use the two narrow getters. Return type narrows to `?array<string, ValidationRule>` in 1.25.0.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.23.0...1.24.0

## 1.23.0 - 2026-04-23

### Added

- Per-item pre-evaluation for `required_if`, `required_unless`, `prohibited_if`, `prohibited_unless` via new `ValueConditionalReducer`. Wildcard items rewrite to bare `required`/`prohibited` (fast-checkable) or drop. Custom `{field}.{rule}` messages and `validation.custom.*` overrides preserved.
- `ArrayRule::addEachRule($key, $rule)` and `mergeEachRules($rules)`.
- `FieldRule::addChildRule($key, $rule)` and `mergeChildRules($rules)`.
- `CannotExtendListShapedEach` exception when calling these on list-form `each(VR)`.
- `RuleSet::isEmpty()` and `RuleSet::hasObjectRules()`.

### Changed

- `add*Rule` collisions throw `LogicException`; empty keys throw `InvalidArgumentException`. Use `merge*Rules` for later-wins replacement.
- `ArrayRule` storage refactored — `eachRules` always `?array<string, ValidationRule>`; separate `?ValidationRule $eachListRule` slot. `getEachRules()` return shape unchanged for BC.
- `array_merge` inside loops replaced with collect-then-merge in `BatchDatabaseChecker::queryValues()`, `ArrayRule::buildEachNestedRules`/`buildChildNestedRules`, `FieldRule::buildNestedRules`.

### Fixed

- Per-item validator cache collision when a reducer produced different effective rule strings for items with the same field set. Cache key now routes through `RuleCacheKey::for()` (string content verbatim, stable fingerprint for objects/scalars/arrays).
- `compileFluentRules()` honors an explicitly empty `$rules = []` instead of falling back to `rules()`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.22.0...1.23.0

## 1.22.0 - 2026-04-23

### Added

- Three batched-DB validation guards (filter → dedup → cap → query):
  
  1. Per-item type pre-filter — `integer`/`numeric`/`uuid`/`ulid`/`string` rules drop values pre-query.
  2. Parent `max:N` short-circuit — over-limit input fails on parent attribute, zero queries.
  3. Hard cap per `(table, column, rule-type)` group via `BatchDatabaseChecker::$maxValuesPerGroup` (default `10_000`).
  
- `BatchLimitExceededException` (`REASON_PARENT_MAX`, `REASON_HARD_CAP`).
  
- Static helper `BatchDatabaseChecker::filterValuesByType(array $values, array|string $itemRules): array`.
  

### Fixed

- Latent `exists` + `unique` conflation when the same `(table, column)` carried both — `registerLookups` now refuses to batch and falls back to the default `DatabasePresenceVerifier`.

### Behavioural change

- Documented entry points (`HasFluentRules`, `RuleSet::validate()`, `RuleSet::check()`) still throw `ValidationException`. Direct `$ruleSet->prepare()` consumers may observe raw `BatchLimitExceededException`.

### Known scope

- Only `max:N` inspected on the parent (not `size`/`between`/outer-ancestors). Numerically-indexed wildcards only. `failedValidation()` does not fire on parent-max / hard-cap paths.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.21.0...1.22.0

## 1.21.0 - 2026-04-22

### Changed

- `ArrayRule::contains()` / `doesntContain()` route through `Rules\Contains` / `Rules\DoesntContain` on Laravel 12+, with CSV-quoting and enum resolution.
- Signature widened: accepts single array, `Arrayable`, `BackedEnum` (uses `value`), `UnitEnum` (uses `name`), plus existing scalar varargs.
- `->message()` / `messageFor()` now bind to `'contains'` / `'doesnt_contain'` keys.

### Fixed

- Silent data corruption — values containing commas or quotes were split by Laravel's `str_getcsv` parser. L11 now uses CSV-escaped pipe-string fallback; L12+ uses object form.

### Added

- `InvalidArgumentException` on multi-array varargs (`->contains(['a'], ['b'])`).
- `RuntimeException` on `doesntContain()` under Laravel 11.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.20.0...1.21.0

## 1.20.0 - 2026-04-22

### Added

- Inline `message:` named arg on every non-variadic rule method and every factory with a stable error-lookup key.
- Factories that seed `$lastConstraint` so `->message()` works without `messageFor`: `string`, `numeric`, `boolean`, `accepted`, `declined`, `file`, `image`, `array`, `email`.
- Factory `message:` support: `string`, `numeric`, `integer`, `boolean`, `array`, `file`, `image`, `accepted`, `declined`, `email`, `url`, `uuid`, `ulid`, `ip`, `ipv4`, `ipv6`, `macAddress`, `json`, `timezone`, `hexColor`, `activeUrl`, `regex`, `list`.
- `migrate-messages-array` Boost skill — rewrites `messages(): array` overrides into inline `message:` form, with three rewrite tiers (portable / via-`messageFor` / unportable).

### Notes

- Composite methods (`digits`, `digitsBetween`, `exactly`, date `between`, image `width`/`minWidth`/`ratio`) bind `message:` to the last sub-rule; target earlier ones via `messageFor`.
- Not accepted on `message:`: variadic-trailing methods, mode modifiers (`rfcCompliant`/`strict`/Password mode toggles), `FluentRule::date()`/`dateTime()`/`password()` factories, `FluentRule::field()`/`anyOf()`.

### Backwards compatibility

- All new params are optional trailing `?string $message = null`. `->message()` and `->messageFor()` remain first-class; neither deprecated.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.19.0...1.20.0

## 1.19.0 - 2026-04-22

### Added

- Top-level shorthand factories: `FluentRule::ipv4()`, `ipv6()`, `macAddress()`, `json()`, `timezone()`, `hexColor()`, `activeUrl()`, `regex(pattern)`, `list()`, `enum(class)`. Each accepts an optional `?string $label`.
- `FluentRule::declined()` — symmetric sibling of `accepted()`. `->declinedIf(...)` replaces base `declined`.
- `NumericRule` sign helpers: `positive()` (`gt:0`), `negative()` (`lt:0`), `nonNegative()` (`gte:0`), `nonPositive()` (`lte:0`).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.18.0...1.19.0

## 1.18.0 - 2026-04-21

### Added

- `FieldRule::__call`/`__callStatic` override — type-specific methods on `FluentRule::field()` now throw `UnknownFluentRuleMethod` (extends `BadMethodCallException`) naming the correct typed builder. Hint table reflection-derived from typed builder public methods.
- `BansFieldRuleTypeMethods` arch helper at `Testing/Arch/` for Pest/PHPUnit. Walks paths with `nikic/php-parser` (`^5.0`, `suggest`-only).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.17.1...1.18.0

## 1.17.1 - 2026-04-20

### Changed

- `FluentRulesTester` promoted to `@api` — public methods locked under semver.
- `FastCheckCompiler` split into per-family compilers under `src/FastCheck/` (`CoreValueCompiler`, `ItemContextCompiler`, `PresenceConditionalCompiler`, `ProhibitedCompiler`, plus utilities). Public API unchanged.
- Per-item validation loop extracted from `RuleSet` into `src/Internal/` (`ItemRuleCompiler`, `ItemErrorCollector`, `ItemValidator`).

### Added

- `prohibited|sometimes` and `prohibited|bail` (and orderings) now fast-check.
- Nightly CI leg against `laravel/framework:dev-master` + `orchestra/testbench:dev-master` on PHP 8.4.

### Fixed

- Defensive guards in `FastCheckCompiler::sizePair`, `BatchDatabaseChecker::uniqueStringValues`, `PrecomputedPresenceVerifier::flip` — silent skip on malformed input rather than `TypeError`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.17.0...1.17.1

## 1.17.0 - 2026-04-20

### Added

- `SanderMuller\FluentValidation\Contracts\FluentRuleContract` (extends `Illuminate\Contracts\Validation\ValidationRule`) implemented by all 11 rule classes (`AcceptedRule`, `ArrayRule`, `BooleanRule`, `DateRule`, `EmailRule`, `FieldRule`, `FileRule`, `ImageRule`, `NumericRule`, `PasswordRule`, `StringRule`). Carries the universally-shared modifier/conditional/metadata/`SelfValidates`/`Conditionable` surface. Type-specific methods stay on concrete classes.

### Docs

- README "Using with `validateWithBag`" updated to the 1.16.0 `RuleSet::from(...)->withBag(...)->validate(...)` chain.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.16.0...1.17.0

## 1.16.0 - 2026-04-20

### Added

- `FluentRule::field()->prohibited()` is fast-checkable when alone (optionally with `nullable`/`sometimes`). Combinations stay on slow path.
- `RuleSet::withBag(string $name)` — mirrors `Validator::validateWithBag`. Sets the thrown `ValidationException::$errorBag`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.15.1...1.16.0

## 1.15.1 - 2026-04-20

### Changed

- PHPStan baseline reduced from 114 entries / 343 lines to 14 entries / 85 lines.
- `PresenceConditionalReducer` extracted from `RuleSet` (`@internal`, `final`, static-only).

### Fixed

- `FastCheckCompiler::sizePair` — defensive type guards before `count`/`mb_strlen`/numeric ops.
- `BatchDatabaseChecker::uniqueStringValues` — coerce unknown shapes to empty string instead of `strval` `TypeError`.
- `PrecomputedPresenceVerifier::flip` — scalar/Stringable guard; skip unknown shapes.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.15.0...1.15.1

## 1.15.0 - 2026-04-19

### Added

- Per-item pre-evaluation for `required_with`, `required_without`, `required_with_all`, `required_without_all` inside wildcard groups. Reducer rewrites active to `required`, drops inactive, preserves rules with custom messages on the original rule name.
- Detection of message overrides via `{field}.{rule}` map keys (bare/wildcard-prefixed/parent-prefixed) and `validation.custom.*` translator entries (including `Str::is`-matched wildcard keys).

### Fixed

- Parameter parsing for presence conditionals now uses `str_getcsv` to match Laravel's `ValidationRuleParser::parseParameters` exactly.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.14.0...1.15.0

## 1.14.0 - 2026-04-19

### Added

- `FluentRule::accepted()` factory — permissive opt-in (`true`/`1`/`'1'`/`'yes'`/`'on'`/`'true'`) without conflicting `boolean` base. `->acceptedIf(...)` replaces the unconditional base.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.13.2...1.14.0

## 1.13.2 - 2026-04-19

### Fixed

- `FluentRulesTester::actingAs()` was a no-op on Livewire class-string targets. Lifted user-binding into shared `applyActingAs()` helper.
- Test-only `app.key` set in Testbench env — Livewire test renders need it.

### Docs

- README split Livewire test shapes into "component-flow dispatch" (class-string + `set`/`call`) vs "rules-only shape" (`rules()` array + `with`).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.13.1...1.13.2

## 1.13.1 - 2026-04-19

### Fixed

- 1.13.0's `composer.json` shipped with a broken `repositories` entry.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.13.0...1.13.1

## 1.13.0 - 2026-04-19

### Added

- Livewire component target — `FluentRulesTester::for(Component::class)` routes through `Livewire::test()`. Supports `set($key, $value)` / `set([...])`, `call($action, ...$args)`, `andCall(...)` (queued append-order). Captures both `validate()` and `addError(...)` errors. Per-dispatch state consumption.
- `FluentRulesTester::failsWithAny($prefix)` — inclusive prefix match (exact OR `$prefix.*`).
- `FluentRulesTester::failsOnly($field, $rule = null)` — exactly-one matching error key.
- `FluentRulesTester::doesNotFailOn(...$fields)`.
- `RuleSet::modify($field, fn ($rule))` — clones stored rule before callback. Throws `LogicException` on missing key.

### Notes

- `livewire/livewire` is a soft dev dep; `class_exists` guard avoids hard fatal in PHPUnit-only suites.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.12.3...1.13.0

## 1.12.3 - 2026-04-19

### Added

- `RuleSet implements IteratorAggregate` — spread (`[...$ruleSet]`) works without `->toArray()`.
- `RuleSet::all()` — alias of `toArray()`.
- `HasFluentRules` and `HasFluentValidation` auto-unwrap `RuleSet` from `rules()`.

### Docs

- `FluentRule::rule()` docblock clarifies it mutates the receiver.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.12.2...1.12.3

## 1.12.2 - 2026-04-18

### Added

- `FluentRulesTester::withRoute(array $params)` — bind route parameters for `$this->route(name)` lookups in `authorize()`/`rules()`.
- `FluentRulesTester::actingAs($user, $guard = null)`.
- `RuleSet::only()` / `except()` accept array form in addition to variadic.

### Docs

- `failsWith()` docblock notes `FluentRule::integer()` compiles to `numeric|integer` and fails as `Numeric` on non-numeric input.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.12.1...1.12.2

## 1.12.1 - 2026-04-18

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.12.0...1.12.1

## 1.12.0 - 2026-04-18

### Added

- `FluentRulesTester` — testing surface for FluentRule chains, RuleSets, FormRequest class-strings, and FluentValidator class-strings. `with(array)` required before assertions.
  
  - Assertions: `passes()`, `fails()`, `failsWith($field [, $rule])`, `failsWithMessage($field, $key, $replacements = [])`, `assertUnauthorized()`, `errors()`, `validated()`.
  - FormRequest path uses `createFrom()` + `validateResolved()`; records `ValidationException` / `AuthorizationException` instead of rethrowing.
  
- Optional Pest expectations at `src/Testing/PestExpectations.php`: `toPassWith`, `toFailOn`, `toBeFluentRuleOf`. `class_exists`-guarded on `Pest\Expectation`.
  
- `RuleSet::only(...$fields)`, `except(...$fields)`, `put($field, $rule)`, `get($field, $default = null)`.
  

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.11.0...1.12.0

## 1.11.0 - 2026-04-17

### Added

- Fast-check for presence-conditional rules `required_with`, `required_without`, `required_with_all`, `required_without_all` (multi-param). Composes with item-aware date / `same` / `different` / `confirmed` / `gt`/`gte`/`lt`/`lte` rules from 1.10.0.
- `FastCheckCompiler::compileWithPresenceConditionals(string $ruleString): ?\Closure`. Picked up automatically by `RuleSet::buildFastChecks` after `compile()` and `compileWithItemContext()`.
- `isLaravelEmpty()` helper centralizing presence semantics (null / `trim() === ''` / empty array / empty `Countable`).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.10.0...1.11.0

## 1.10.0 - 2026-04-17

### Added

- Item-aware fast-check for cross-field rules: date field-refs (`after`/`before`/`after_or_equal`/`before_or_equal`/`date_equals`), `same`/`different` (single-param), `confirmed`/`confirmed:custom`, sized comparisons with type flag (`numeric|gt:`, `string|gt:`, `array|gte:`, `integer|lte:`, etc.).
- `FastCheckCompiler::compileWithItemContext(string $ruleString, ?string $attributeName = null): ?\Closure`. Used as fallback by `RuleSet::buildFastChecks`.

### Notes

- Slow-path remains for: untyped `gt`/`gte`/`lt`/`lte`, `date_format:X` + date field-ref combos, multi-param `different:a,b,c`, custom Rule objects/closures, `distinct`, `exists`/`unique` with closure callbacks.
- Rector `RepeatedOrEqualToInArrayRector` skipped on `src/FastCheckCompiler.php`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.9.2...1.10.0

## 1.9.2 - 2026-04-17

### Added

- Fast-check date field references — `after:FIELD`, `after_or_equal:FIELD`, `before:FIELD`, `before_or_equal:FIELD`, `date_equals:FIELD` resolved in closure at call time.
- `FastCheckCompiler::compileWithItemContext(string $ruleString): ?\Closure`.

### Notes

- Pre-filter limits re-parse to rules containing `after:`/`before:`/`date_equals:` to avoid noise on unrelated rules.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.9.1...1.9.2

## 1.9.0 - 2026-04-15

### Added

- `RuleSet::check()` returns immutable `Validated` result. Methods: `passes()`, `fails()`, `errors()`, `firstError($field)`, `validated()`, `safe()`, `validator()`.
- Fast-check closures now apply to flat top-level rules (not just wildcards).

### Fixed

- FastCheckCompiler rewrite for Laravel parity (75 drifts fixed): null no longer short-circuits to pass; `nullable` only bypasses null when no implicit rule fires; `'' + non-implicit` passes (`presentOrRuleIsImplicit`); `required` fails on empty arrays; `array|min`/`max` use `count()`; `alpha`/`alpha_dash`/`alpha_num` accept int/float, reject bool/null/array; `regex`/`not_regex` require `is_string || is_numeric`; `in`/`not_in` reject non-scalars; dotted rule keys fall through to Laravel in non-wildcard path.

### Changed

- `filled` and `sometimes` route through Laravel (presence tracking unavailable in closure).
- `min`/`max` without type flag (`string`/`array`/`numeric`/`integer`) are non-fast-checkable.

### Breaking

- Code that relied on previous lenient null behavior may now fail. Add `nullable` to rules that should accept null.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.8.2...1.9.0

## 1.8.2 - 2026-04-15

### Fixed

- Added `@return array<string, array<mixed>>` PHPDoc to `RuleSet::compileToArrays()`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.8.1...1.8.2

## 1.8.1 - 2026-04-15

### Changed

- `HasFluentValidationForFilament` now uses standard `validate()`/`validateOnly()` method names. Consumers add an `insteadof` block for `validate`, `validateOnly`, `getRules`, `getValidationAttributes`.
- `getRules()` merges FluentRule-compiled rules with Filament's form-schema rules (previously dropped schema rules). `getValidationAttributes()` merges labels too.
- `validate()`/`validateOnly()` preserve Filament's `form-validation-error` event dispatch and `onValidationError()` hook.

### Notes

- Works with Filament v3, v4 (target `InteractsWithForms`), v5 (target `InteractsWithSchemas`).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.8.0...1.8.1

## 1.8.0 - 2026-04-15

### Added

- `HasFluentValidationForFilament` trait — for Livewire components using Filament's `InteractsWithForms`/`InteractsWithSchemas`. Exposes `validateFluent()` (compiles FluentRule, extracts labels/messages, delegates to Filament's `validate()`).
- `RuleSet::compileWithMetadata()` — returns `[rules, messages, attributes]` matching `validate()` parameter order.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.7.1...1.8.0

## 1.7.1 - 2026-04-14

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.7.0...1.7.1

## 1.7.0 - 2026-04-14

### Added

- Full Livewire support in `HasFluentValidation` — overrides `getRules()`, `getMessages()`, `getValidationAttributes()` in addition to `validate()`/`validateOnly()`.
- `each()` and `children()` work in Livewire — flattened to wildcard/fixed-path keys before Livewire reads them.
- Labels (`->label()`) and messages (`->message()`) auto-extracted for Livewire validation.
- `$rules` property support (in addition to `rules()` method).
- BackedEnum values accepted directly by `excludeIf`, `excludeUnless`, `requiredIf`, `requiredUnless`, `prohibitedIf`, `prohibitedUnless`, `presentIf`, `presentUnless`, `missingIf`, `missingUnless` — auto-serialized to backing value.
- `RuleSet::flattenRules()` public method for wildcard-preserving expansion.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.6.0...1.7.0

## 1.6.0 - 2026-04-12

### Added

- Fast-check date rules — `date`, `date_format`, `after`, `before`, `after_or_equal`, `before_or_equal`, `date_equals` with literal dates fast-checked via `strtotime()`. Field references fall through.
- Fast-check `array` and `filled`.
- Nested wildcard fast-checks — patterns like `options.*.label` expanded within per-item closure.
- `FluentRules` marker attribute — for migration tooling detection. No runtime effect.

### Improved

- `OptimizedValidator` pre-groups attributes by wildcard pattern; uses `Arr::dot()` for O(1) flat lookups.
- `BatchDatabaseChecker` — `uniqueStringValues()` uses `SORT_STRING`.
- `PrecomputedPresenceVerifier` — string-cast flip maps + `isset()` for O(1) lookups; fixes int/string type mismatch.
- `RuleSet` — `$flatRules` threaded through `prepare`/`expand`/`separateRules`.

### Companion package

- [`sandermuller/laravel-fluent-validation-rector`](https://github.com/sandermuller/laravel-fluent-validation-rector) — 6 Rector rules to migrate native Laravel validation to FluentRule.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.5.0...1.6.0

## 1.5.0 - 2026-04-12

(Same content as 1.6.0 — see above.)

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.4.1...1.5.0

## 1.4.1 - 2026-04-10

### Fixed

- PHP 8.2 compat — removed typed constant (`private const int`) from `BatchDatabaseChecker` (PHP 8.3+ syntax).
- Excluded `src/Rector` from PHPStan; removed stale baseline entries.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.4.0...1.4.1

## 1.4.0 - 2026-04-10

### Added

- Batched database validation for wildcard arrays — `exists`/`unique` on wildcard fields run a single `whereIn` instead of one query per item. Works in `RuleSet::validate()` and `HasFluentRules`. Scalar `where()` clauses batched too; closure callbacks fall through.
- Classes: `BatchDatabaseChecker`, `PrecomputedPresenceVerifier`.

### Notes

- Original `Exists`/`Unique` rule objects retained, so custom messages, attributes, `ignore()`, `validated()` work unchanged.
- Safety guards: closure callbacks not batched; rules without explicit column not batched; custom presence verifiers skip batching; non-wildcard never batched; falls back to original verifier for any non-precomputed rule.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.3.0...1.4.0

## 1.3.0 - 2026-04-10

### Added

- `RuleSet::failOnUnknownFields()` — unknown keys emit a `prohibited` error. Mirrors Laravel 13.4's `FormRequest::failOnUnknownFields`.
- `RuleSet::stopOnFirstFailure()` — works across top-level fields, wildcard groups, and per-item.

### Docs

- `messageFor()` promoted to primary recommendation. README labels note links all four extraction-supporting paths.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.2.0...1.3.0

## 1.2.0 - 2026-04-10

### Added

- `FluentRule::macro()` — register custom factory methods.
- `RuleSet` is now `Macroable`.

### Improved

- `HasFluentValidation` — explicit `mixed` types for PHP 8.5; private narrowing helpers (`toNullableArray`, `toStringMap`); `compileFluentRules()` is `protected`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.1.0...1.2.0

## 1.1.0 - 2026-04-08

### Added

- Complete Laravel 13 rule coverage — every native validation rule has a fluent method.
- Field modifiers: `presentIf`, `presentUnless`, `presentWith`, `presentWithAll`, `requiredIfAccepted`, `requiredIfDeclined`, `prohibitedIfAccepted`, `prohibitedIfDeclined`.
- Array methods: `contains(...$values)`, `doesntContain(...$values)`.
- String method: `encoding($encoding)`.
- Factory shortcuts: `FluentRule::url()`, `uuid()`, `ulid()`, `ip()`.
- Debugging: `->toArray()`, `->dump()`, `->dd()` on rules; `RuleSet::from(...)->dump()`/`->dd()`.

### Fixed

- `presentIf`/`presentUnless`/`presentWith`/`presentWithAll` now correctly trigger validation for absent fields in self-validation.
- `FluentRule::field()->toArray()` returns `[]` instead of `['']`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.0.1...1.1.0

## 1.0.1 - 2026-04-07

### Fixed

- `$stopOnFirstFailure = true` on a FormRequest using `HasFluentRules` is now honored.
- Precognitive request support — `HasFluentRules` filters rules to submitted fields via `filterPrecognitiveRules()`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/1.0.0...1.0.1

## 1.0.0 - 2026-04-06

Stable release. API locked under semver.

### Surface

- 12 rule types: `string`, `integer`, `numeric`, `email`, `password`, `date`, `dateTime`, `boolean`, `array`, `file`, `image`, `field`, plus `anyOf` (Laravel 13+).
- 3 integration paths: `HasFluentRules` (FormRequest), `HasFluentValidation` (Livewire), `FluentValidator` (custom).
- 25 rules fast-checked in pure PHP. Partial fast-check for mixed rule sets.
- `each()` / `children()`, `->label()`, `->message()`, `->messageFor()`, `Email::default()` / `Password::default()` integration, `RuleSet`, `RuleSet::compileToArrays()`, `whenInput()`, macros, Octane-safe.
- Laravel Boost skills.

### Requirements

- PHP 8.2+, Laravel 11/12/13.

### Since 0.5.2

- Fixed PHPStan CI failure in `compileToArrays()` return type.
- Reduced PHPStan baseline 17 → 14.
- Removed `minimum-stability: dev`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.5.3...1.0.0

## 0.5.3 - 2026-04-06

### Added

- `sandermuller/package-boost` for AI skills/guidelines management.
- `.ai/` directory with code-review, backend-quality, bug-fixing, evaluate, write-spec, implement-spec, pr-review-feedback, autoresearch skills.
- `.mcp.json` — Laravel Boost MCP config.
- `CONTRIBUTING.md`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.5.2...0.5.3

## 0.5.2 - 2026-04-06

### Added

- `RuleSet::compileToArrays()` — returns `array<string, array<mixed>>`. For Livewire's `$this->validate()` in Filament components where `HasFluentValidation` collides with `InteractsWithSchemas`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.5.1...0.5.2

## 0.5.1 - 2026-04-06

### Added

- `RuleSet::compileToArrays()` (see 0.5.2).

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.5.0...0.5.1

## 0.5.0 - 2026-04-06

### Breaking

- `FluentRule::email()` uses `Email::default()` when configured via `Email::defaults()`. Opt out with `FluentRule::email(defaults: false)`.

### Added

- `defaults: false` parameter on `FluentRule::email()` and `FluentRule::password()`.
- Boost guidelines file — always-on agent context.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.5...0.5.0

## 0.4.5 - 2026-04-06

### Fixed

- Reverted `Email::default()` auto-application from 0.4.4. `FluentRule::email()` returns to basic `'email'`. Use `->rule(Email::default())` explicitly.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.4...0.4.5

## 0.4.4 - 2026-04-06

### Added

- `FluentRule::integer()` — shorthand for `numeric()->integer()`.
- `FluentRule::email()` uses `Email::default()` when configured. (Reverted in 0.4.5.)
- `->messageFor('rule', 'msg')` — position-independent message attachment.
- `->notIn()` accepts scalars.
- `same()`, `different()`, `confirmed()` on `FieldRule`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.3...0.4.4

## 0.4.3 - 2026-04-06

### Fixed

- Failed-rule identifiers (`Required`, `Min`, `Max`, ...) exposed in `$validator->failed()` from self-validation. Fixes Livewire `assertHasErrors(['field' => 'rule'])` without the `HasFluentValidation` trait.

### Added

- `fluent-validation-livewire` Boost skill.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.2...0.4.3

## 0.4.2 - 2026-04-05

### Added

- `confirmed()` on `PasswordRule`.
- `min()` on `PasswordRule` (chain method, in addition to constructor `password(min: ...)`).

### Fixed

- Boost skill no longer prompts.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.1...0.4.2

## 0.4.1 - 2026-04-05

### Fixed

- Compiled rule ordering — presence modifiers (`required`, `nullable`, `bail`) come before type constraint. `FluentRule::string()->required()` compiles to `required|string`.

### Added

- `OptimizedValidator` pre-evaluates `exclude_unless` / `exclude_if` before validation loop.
- `RuleSet::validate()` pre-computes reduced rule sets per unique condition value, caches validators by signature.
- Re-check fast-check eligibility after exclude evaluation.
- `FluentRule::password()` uses `Password::default()` when configured. Override via `password(min: 12)`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.4.0...0.4.1

## 0.4.0 - 2026-04-05

### Added

- `HasFluentValidation` trait for Livewire — overrides `validate()`/`validateOnly()`, compiles FluentRule, extracts labels/messages, expands wildcards. Uses Livewire's `getDataForValidation()` / `unwrapDataForValidation()`. Note: use flat wildcard keys for Livewire array fields, not `each()`.
- `in()` and `notIn()` accept `Arrayable`.

### Fixed

- `Exists`, `Unique`, `Dimensions` stay as objects (only `In`/`NotIn` stringified) to preserve closure-based `where()` constraints.
- `toKilobytes()` uses 1000 (decimal) matching Laravel's `File` rule. `'5mb'` → 5000 KB.
- Octane-safe `OptimizedValidator` — factory resolver restored via try/finally.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.6...0.4.0

## 0.3.6 - 2026-04-05

### Fixed

- Integer fast-check — replaced `(int) $v === $v` with `filter_var($v, FILTER_VALIDATE_INT)` to match `validateInteger`.
- Removed `date` and `filled` from fast-check (`strtotime` diverges from Laravel's `date_parse`; `filled` needs key-presence context).
- `HasFluentRules` factory resolver swap wrapped in try/finally.
- `WildcardExpander` depth limit of 50 levels.

### Added

- `distinct()` on `ArrayRule`.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.5...0.3.6

## 0.3.5 - 2026-04-04

### Fixed

- Date fast-check — replaced `Carbon::parse()` (throws on invalid; `getTimestamp()` never returns false) with `strtotime()`. Added `DateFuncCallToCarbonRector` to skip list.
- `benchmark.php` updated for `buildFastChecks()` tuple return.

## 0.3.4 - 2026-04-04

### Added

- Partial fast-check path — fast-checkable fields validated with PHP closures even when other fields in the wildcard group fall back to Laravel.
- Stringified `In`, `NotIn`, `Exists`, `Unique`, `Dimensions` during compilation, enabling fast-check.
- Fast-check coverage expanded to 25 rules: `email`, `url`, `ip`, `uuid`, `ulid`, `alpha`, `alpha_dash`, `alpha_num`, `accepted`, `declined`, `filled`, `not_in`, `regex`, `not_regex`, `digits`, `digits_between`. (Note: some reverted in later releases — see 0.3.6, 1.9.0.)

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.3...0.3.4

## 0.3.3 - 2026-04-04

### Added

- `HasFluentRules` conditionally creates `OptimizedValidator` when fast-checkable wildcard rules are detected.
- `FastCheckCompiler` — shared rule-string-to-closure compiler used by `RuleSet` and `OptimizedValidator`.

### Changed

- `FluentFormRequest` reduced to `class FluentFormRequest extends FormRequest { use HasFluentRules; }`.
- `RuleSet::validate()` split into `separateRules`, `validateWildcardGroups`, `validateItems`, `passesAllFastChecks`, `throwValidationErrors`.
- `SelfValidates::validate()` split into `buildRulesForAttribute`, `buildMessages`, `buildAttributes`, `forwardErrors`.
- `buildCompiledRules()` ordering — presence modifiers, then strings, then other object rules.

### Fixed

- `accepted`/`declined` correctly bail to Laravel instead of being silently ignored.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.2...0.3.3

## 0.3.2 - 2026-04-04

### Fixed

- `ArrayRule::compiledRules()` now includes `array` type — `FluentRule::array()->nullable()` compiles to `array|nullable` (was `nullable`).
- Cloning a `FluentRule` after `compiledRules()` no longer inherits stale cache. Enables `(clone $rules[self::TYPE])->rule($extraClosure)`.
- `OptimizedValidator::validateAttribute()` signature matches parent.

### Changed

- `HasFluentRules` conditionally uses `OptimizedValidator` when fast-checkable wildcard rules present.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.1...0.3.2

## 0.3.1 - 2026-04-04

### Fixed

- `ArrayRule::compiledRules()` includes `array` type (see 0.3.2).
- Clone support for FormRequest inheritance.
- `OptimizedValidator::validateAttribute()` signature.

### Added

- Callback support for `exists()` and `unique()` — optional `?Closure $callback` 3rd arg for `->where()`/`->whereNull()`/`->ignore()`.
- `FluentFormRequest` base class.
- Release benchmark workflow.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.3.0...0.3.1

## 0.3.0 - 2026-04-04

### Added

- `FluentFormRequest` — `FormRequest` + `HasFluentRules` + per-attribute fast-check via `OptimizedValidator`.
- `OptimizedValidator` — `Validator` subclass overriding `validateAttribute()` with per-attribute fast-check cache.
- Callback support for `exists()` and `unique()` (optional `?Closure $callback` 3rd arg).
- Release benchmark workflow.

### Fixed

- `compiledRules()` delegates to `buildValidationRules()`; only joins to pipe-string when all rules are strings.

**Full Changelog**: https://github.com/SanderMuller/laravel-fluent-validation/compare/0.2.4...0.3.0

## 0.2.4 - 2026-04-04

### Fixed

- Object rules (`ExcludeIf`, `RequiredIf`, `ProhibitedIf`) come before string constraints in compiled output.
- Closure-based conditional rules no longer eagerly stringified during compilation.

## 0.2.3 - 2026-04-03

### Fixed

- `FluentValidator` and `HasFluentRules` reverted to safe `prepare()` path for cross-field wildcard compatibility.
- Removed `OptimizedValidator` (per-item optimization remains in `RuleSet::validate()`).

## 0.2.0 - 2026-04-03

### Added

- `HasFluentRules` trait for FormRequest integration.
- `FluentValidator` base class.
- Per-item validation optimization in `RuleSet::validate()`.

## 0.1.3 - 2026-04-03

### Added

- `RuleSet::prepare()` — single-call pipeline returning `PreparedRules` DTO.
- `optimize-validation` Boost skill.

## 0.1.2 - 2026-04-03

### Fixed

- Bool serialization in conditional rule values (`false` no longer becomes empty string).

## 0.1.1 - 2026-04-03

### Fixed

- Laravel 11 CI compat.
- Security improvement for conditional rule handling.

## 0.1.0 - 2026-04-03

### Added

- `FluentRule` factory: `string`, `numeric`, `date`, `dateTime`, `boolean`, `array`, `email`, `file`, `image`, `password`, `field`, `anyOf`.
- `RuleSet` builder: `from()`, `field()`, `merge()`, `when()`/`unless()`, `expandWildcards()`, `validate()`.
- `WildcardExpander` (O(n) tree traversal).
- Inline labels via constructor (`FluentRule::string('Full Name')`).
- `message()` and `fieldMessage()` for per-rule custom error messages.
- `each()` (wildcard child rules) and `children()` (fixed-key child rules) on `ArrayRule`.
- `whenInput()`.
- Conditional modifiers: `requiredIf`, `requiredUnless`, `excludeIf`, `excludeUnless`, `prohibitedIf`, `prohibitedUnless`.
- `in()` and `notIn()` accept BackedEnum class names.
- Field modifiers: `required`, `nullable`, `sometimes`, `present`, `filled`, `bail`, `exclude`.
- `Macroable` and `Conditionable` support.
- `fluent-validation` Boost skill.
