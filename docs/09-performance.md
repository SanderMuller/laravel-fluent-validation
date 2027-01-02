# Performance

The measured numbers are on [Benchmarks](10-benchmarks.md); this page is the mechanisms behind them.

The gain is large for requests with many fields or wildcard arrays, such as imports and bulk edits. On a 3-field form it is microseconds.

The optimized entry points are `HasFluentRules` on a form request, `FluentValidator`, and `RuleSet::validate()`. They add five optimizations. A Livewire component with `HasFluentValidation` gets only the first one, for `validate()`, because Livewire makes the validator itself:

- [**O(n) wildcard expansion**](#on-wildcard-expansion): replaces Laravel's O(n²) `Arr::dot()` + regex expansion with a single tree walk
- [**Pre-evaluation of conditional rules**](#pre-evaluation-of-conditional-rules): resolves `exclude_unless`/`exclude_if` before validation and removes excluded attributes from the rule set
- [**Fast-check closures**](#fast-check-closures): compiles 60+ rules into PHP closures that skip Laravel's validator entirely for passing values
- [**Batched database validation**](#batched-database-validation): turns N `exists`/`unique` queries into a single `whereIn`
- [**Rule-parse memoization**](#rule-parse-memoization): parses each rule string once per worker for the rules that fall through to Laravel

A form request with `HasFluentRules` also [validates with RuleSet first](#form-requests-validate-with-ruleset-first).

## O(n) wildcard expansion

Laravel's `explodeWildcardRules()` flattens data with `Arr::dot()` and matches regex patterns against every key. For each wildcard rule, it scans every key in the flattened array, making the expansion O(n²). The package walks the data once instead.

## Pre-evaluation of conditional rules

Rules like `exclude_unless` and `exclude_if` are evaluated before the validator starts. Excluded attributes are removed from the rule set entirely, so the validator only sees the rules that actually apply. For a payload with 100 items and 47 conditional fields, this reduces the rule set from ~4,700 to ~200. With `stopOnFirstFailure`, Laravel does not reach the exclude rules after the first failure, so they run in Laravel's own loop. They also run in Laravel's loop when code reads or changes the rules before the validator runs, for example with `getRules()` or `sometimes()`.

For fields inside `each()`, `RuleSet::validate()` gives the fluent `->excludeIf()` and `->excludeUnless()` with a field reference the same pre-evaluation, for example `FluentRule::boolean()->excludeUnless('interactions.*.type', 'chapter')`.

## Fast-check closures

The package compiles 60+ rules into PHP closures that bypass Laravel's validator when values pass. Coverage:

- **Type checks:** `string`, `numeric`, `email`, `date`, `array`, `list`, `boolean`, `in`, `regex`
- **Sizes:** `min`, `max`, `between` and `size`, with or without a type rule
- **Formats and contents:** for example `url`, `uuid`, `ipv4`, `json`, `timezone`, `mac_address`, `hex_color`, `decimal`, `multiple_of`, `starts_with`, `lowercase`, `contains` and the keys of `array:name,price`. `email` with a `dns` check goes through Laravel.
- **Presence gates:** `required`, `prohibited`, `filled`, `present`, `missing`
- **Date / size / equality comparisons:** literal dates plus wildcard-sibling references (`after:items.*.start_date`, `gte:items.*.min_price`, `same:items.*.password`, `confirmed`), also for a date with one `date_format`
- **Presence-conditional:** `required_with`, `required_without`, `required_with_all`, `required_without_all`
- **Value-conditional:** `required_if`, `required_unless`, `prohibited_if`, `prohibited_unless`

The conditional rules are resolved per item: they become `required` or `prohibited` when active, and are dropped when not.

A `string|max:255` rule becomes `is_string($v) && strlen($v) <= 255`. Values that pass never reach the validator. Values that fail go to Laravel, so the error messages stay the same. Fast-checks apply to wildcard rules and to top-level rules, also with a nested key such as `address.city`.

With `RuleSet`, and in a form request that [validates with it first](#form-requests-validate-with-ruleset-first), a field that mixes rule strings with closures or plain `ValidationRule` objects (`['required', 'string', new MinWords(100)]`) is fast-checked too, and so is a field with Laravel's enum rule, which `->enum()` adds. Elsewhere, a required enum field is fast-checked when its other rules are rule strings that have a fast check.

Closures that take the validator as their fourth argument, rule objects that read the validator or its data, implicit rule objects, and `exists`/`unique` with closure callbacks go through Laravel. A custom validator extension, or a validator-aware rule object that is not Laravel's or this package's, can read the rules of every field. The validator gives such a rule the rules that Laravel holds at that point.

## Batched database validation

Laravel runs one query per item for `exists` and `unique` on a wildcard array. `HasFluentRules` and `RuleSet::validate()` read the values of all items in one query instead, also with scalar `where()` clauses. With more than 25 distinct values, a second or third query can follow for the values that have no identical text in the table, because the database decides whether `ANN` equals `ann`. This applies to rule objects such as `Rule::exists('users', 'email')` and to string rules such as `exists:users,email`, and to fields in a nested list such as `orders.*.items.*.id`. Error messages and `validated()` output do not change.

These rules are not batched and run per item: closure callbacks, more than one `where()` on the same column, (on newer Laravel releases) a literal `where()` value of `NULL`, `NOT_NULL` or one that starts with `!`, and (on older Laravel releases) a JSON path column such as `meta->code`. A string rule also runs per item when it has no column, a model class as the table, or an ignored id that is `0` or comes from the data (`[id]`).

A batched query runs before the rules of the items. When the database rejects it, the rule runs one query per item, as Laravel does. So an error such as a missing table throws only when Laravel reaches the rule. In an open transaction, a deadlock or lock timeout on MySQL and any error on SQL Server throw at once, because the database can have ended the transaction.

**Large and hostile input.** Batching reads the raw input before the per-item rules run. Two safeguards keep a large request safe, and neither changes the errors:

- **Per-item rules filter the batch.** Type rules (`integer`, `numeric`, `uuid`, `ulid`, `string`) on each item, and value rules such as `digits`, `regex`, `date`, `date_format`, `in` and a numeric `max` before `exists` or `unique`, drop values that couldn't pass validation anyway, so malformed input like `{"id": "abc"}` never reaches a PostgreSQL `INTEGER` column (which would otherwise raise `invalid input syntax for type integer`). End-user error semantics are unchanged; the per-item rule still reports the error. This holds when the rule comes before `exists` or `unique`, as `FluentRule` orders its type rule: Laravel then skips the database rule for a value that failed it. With `exists` first, Laravel queries the value per item, as it does without batching.
- **Batch limit.** `BatchDatabaseChecker::$maxValuesPerGroup` (default `10_000`) limits the distinct values in one batched query: one per connection, table, column, rule type, set of `where()` clauses and ignored id. Above the limit, that query runs once per item, as Laravel does. Raise it once during boot if your bulk imports send more values:

```php
// app/Providers/AppServiceProvider.php
use SanderMuller\FluentValidation\BatchDatabaseChecker;

public function boot(): void
{
    BatchDatabaseChecker::$maxValuesPerGroup = 50_000;
}
```

Validation does not stop early. A parent array over its `max:N` gets Laravel's errors on the parent and on each item. To refuse a very large request before it is validated, limit the request size, for example in middleware.

## Rule-parse memoization

Laravel parses a rule string such as `max:255` again on every internal check, and again for every array item. The optimized entry points cache each parse in a worker-wide static. Only string rules are cached. On a large array whose rules fall through to Laravel, this roughly halves the remaining time.

All optimizations are Octane-safe. The shared validation factory is never changed.

The state kept across requests is a set of caches keyed by the rules: parse results, compiled checks, and a plan per wildcard rule set. A plan also keeps the rules reduced for up to 256 values of the field its conditional rules read, such as `type`, when the value is at most 128 bytes long. Those values, and the attribute paths that a date rule checks, such as `events.0.start_date`, are the only request data kept.

Each cache resets when it reaches its size cap. Rules that compare with the current time, such as `after:today`, are compiled again on each request.

## Form requests validate with RuleSet first

`HasFluentRules` first validates the request with the per-item engine of `RuleSet`, which does not expand the wildcard rules. When the request passes, the form request uses that result: `validated()` gives the same keys and values as Laravel, in the same order (up to Laravel 13.49, the order of a list that mixes arrays and other values [can differ](https://github.com/SanderMuller/laravel-fluent-validation/blob/main/UPGRADING.md)). When it fails, `RuleSet` gives the error messages, which are the same as Laravel's. The full path runs only when code then reads more than the errors, for example `$validator->failed()`.

A failing request validates again on the full path when:

- a rule is a closure or a `ValidationRule` object. One that already ran does not run again: the full path takes its errors.
- it stops at the first failure (`stopOnFirstFailure`)
- a `withValidator()` method changes the messages, attribute names, value names or replacers of the validator

Such a request costs more than on the full path alone, because `RuleSet` also validates the items up to the first one that fails: up to 50 % more CPU instructions for a simple rule set with 200 items, and up to 80 % with 10 items.

The form request uses only the full path when:

- no rule key has a `*`: the full path is faster for such a request
- it is precognitive
- the validation factory makes a subclass of `Illuminate\Validation\Validator`, see below
- an exclude rule comes after a rule other than `bail`, `nullable` or `sometimes`. An `exclude_if` or `exclude_unless` may also come after a `required_if` or `prohibited_if` that reads the same field, if it keeps the field for each value of that rule, as in `required_if:type,a|exclude_unless:type,a`
- a rule reads the data or the validator (`DataAwareRule`, `ValidatorAwareRule`). Laravel's enum rule and `Password` rule do not count.
- a wildcard field has an `exists` or `unique` rule that is [not batched](#batched-database-validation) or a `Password` rule, or a field has an `exists` or `unique` rule with a closure callback. A `Password` rule with `uncompromised()` or `rules()` also counts on a top-level field.
- a rule is an older rule class with a `passes()` method, a closure that takes the validator as its fourth argument, a closure or rule object of your application in a rule list with `Rule::when()`, another rule object of your application that is not a `ValidationRule`, or a rule from `Validator::extend()`. A failing request would run it twice, and a rule that uses up a token, for example, fails the second time.
- a rule key is a top-level `*` or holds an escaped dot
- `RuleSet` expands the wildcard rules itself, for example for a duplicate below `distinct` or for `items.*.*`, see [below](#when-this-wont-help)
- a wildcard rule names a field without `*` in a date rule, a tuple or a rule object, such as `after:start`, `['same', 'code']` or `Rule::date()->before('start')`. Laravel reads such a name as the top-level field. A literal date, such as `after:today`, does not count.

Code that reads or changes the rules of the validator gets the rules of the full path. When the rules have an exclude rule, the first call that reads the rules or the data runs the exclude rules, because Laravel removed the excluded fields.

A form request with a `withValidator()` or `after()` method validates with `RuleSet` first too. What the method does with the validator decides the gain:

- An `after()` method, or a callback that `withValidator()` adds with `$validator->after()`, keeps all of it when it adds an error or reads `validated()` or `safe()`.
- A `withValidator()` method that reads or changes the rules, or changes the data, for example with `getRules()`, `sometimes()` or `setData()`, makes the request use the full path.
- A `withValidator()` method that validates, for example with `fails()`, `validated()` or `errors()`, validates the data twice, as in Laravel. The second time uses the full path.
- Until the full path runs, the `customMessages` and `customAttributes` properties do not hold the messages and labels of `FluentRule` objects. A hook that reads these properties does not see them, and a hook that assigns the properties does not remove them. Use `getDisplayableAttribute()`, `setCustomMessages()` and `setAttributeNames()`, which work as on the full path.

## When this won't help

These cases get little or no speedup:

- **`gt`/`gte`/`lt`/`lte` without a type flag.** Laravel derives comparison type from an accompanying rule (`string`/`array`/`numeric`/`integer`). Without one, these fall through to Laravel. With a type flag, sibling-field comparisons like `numeric|gt:items.*.min_price` are fast-checked.
- **Multi-param `different:a,b,c`.** Single-field `different:a` is fast-checked; comma-list forms fall through.
- **Closures and custom `ValidationRule` objects on the full path of a form request or in `FluentValidator`.** Laravel's validator runs them, so their fields have no fast check.
- **Custom rules on a wildcard field that can read all of the data.** That is a rule object that reads the data or the validator, a closure that takes the validator as its fourth argument, a rule from `Validator::extend()`, and an older rule class with a `passes()` method. `RuleSet` validates each item on its own, so it cannot do that for a rule set with such a rule. It expands the wildcard rules and validates all items in one validator, as a form request on the full path does. The other fields keep their fast checks.
- **Custom rules on more than one wildcard field, in `RuleSet` and form requests.** Two custom rules can share a value, for example when one adds up the prices and the next one checks the sum. So the engine of `RuleSet` runs them field by field after the other rules of the items, which is the order of Laravel. An item that fails a custom rule is then validated again for its messages; the custom rules do not run again. `Rule::can()`, `Rule::anyOf()` with a custom rule in it, and `exists`/`unique` with closure callbacks cannot wait like that. When one of them is on a wildcard field together with another rule that runs your code, `RuleSet` expands the wildcard rules.
- **`distinct` rules with values that are not clearly different.** `RuleSet` compares the values of the field first. When they are all different whole numbers or strings, the items validate one by one. For a duplicate, a decimal number, or a string that PHP reads as another number, such as `1e1`, `RuleSet` expands the wildcard rules and Laravel decides. With `distinct:ignore_case`, that also happens for a string with a character outside ASCII. The other fields keep their fast checks.
- **`items.*.*`, and two rule keys that reach the same field.** `RuleSet` expands these rules, so they merge as they do in Laravel.
- **An exclude rule after a rule that can fail**, such as `string|exclude_unless:type,a`. Laravel runs the rules in order, so such a rule runs in Laravel's own validator. Put the exclude rule before the type rules, as `FluentRule` does. Only `bail`, `nullable`, `sometimes`, and a `required_if` or `prohibited_if` that reads the same field may come before it.
- **Database rules with closure callbacks** (`exists`/`unique` with `->where(fn ...)`). Can't be batched; each item fires its own query.
- **A validator class of your own.** When the validation factory makes a subclass of `Illuminate\Validation\Validator`, for example through `Validator::resolver()`, form requests and `RuleSet` validate with that class, as Laravel does. They still expand the wildcard rules and batch `exists`/`unique` queries, but they do not use fast checks or the rule-parse cache. A `FluentRule` object in a validator of that class does not use fast checks either.
- **A resolver that changes Laravel's class.** When a resolver gives Laravel's class an `after()` hook, messages, attribute names, custom values, an attribute formatter or an exception class, form requests and `RuleSet` copy them to the package's validator and keep the fast checks. `RuleSet` then validates all items in one validator, so the hook runs once. An `ensureExponentWithinAllowedRangeUsing()` callback is copied too, but a request with a number in scientific notation, such as `1e5`, is validated as for a validator class of your own.

> [!TIP]
> **Using Boost?**  
> The `fluent-validation-optimize` skill finds form requests with wildcard rules that are missing `HasFluentRules`, prioritizes them by impact, and adds the trait automatically.
