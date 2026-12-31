# Upgrade Guide

This document describes breaking and constraint-affecting changes between
releases and the steps to adopt them. For the full per-release log, see
[CHANGELOG.md](CHANGELOG.md).

## Upgrading to 1.63 from 1.62

### `RuleSet` returns the fields of an item in the order of the rules

`validated()` and `validate()` of `RuleSet` now give the fields inside an item of
a list in the order of the rules, as Laravel does. Before, they kept the order of
the input. The keys and values do not change.

Code that reads the fields by position, such as `array_values()` or `fputcsv()`,
now gets the same order for each input. Change it when it depends on the order of
the input. The items of a list keep the order of the input.

## Upgrading to 1.61 from 1.60

### Results that match the next Laravel releases

Laravel fixed two results of its validator after 13.49
([laravel/framework#63198](https://github.com/laravel/framework/pull/63198) and
[laravel/framework#63201](https://github.com/laravel/framework/pull/63201)). The
validators of the package give the new results on each version of Laravel that it
supports, so on an older version these results differ from Laravel's own
validator.

- A rule can read a field below an excluded field in each rule order. Before,
  the field was gone when its own rule came first. With `address` excluded,
  `billing` with `required_with:address.street` can now fail, where it passed
  when the rule of `address.street` came before it. `validated()` still leaves
  out the excluded field and the fields below it.
- For a rule key that ends in `*`, such as `items.*`, or has a `*` in a part of a
  name, the errors, the custom rules and the keys of `validated()` follow the
  order of the data. Before, the items that hold a non-empty array came after the
  others. With `stopOnFirstFailure`, the first error can be of another item.

Some results can still follow the installed version of Laravel:

- The fields below an excluded field, when Laravel or the application makes the
  validator: in Livewire components, with `Validator::make()`, and with a
  validator class from `Validator::resolver()`.
- The order of the data, when Laravel expands the wildcard: for `RuleSet`, the
  errors and custom rules of a list inside one item, such as `items.*.tags.*`, and
  rule keys next to a key with an escaped dot.

## Upgrading to 1.57 from 1.56

### Results that now match Laravel

- `validated()` of `RuleSet` and of a form request orders the keys of a nested
  list as Laravel does when a rule key names the item or the list above it,
  and when an exclude rule empties an item.
- An `after()` callback that another `after()` callback adds now runs in
  `FluentValidator` and in a form request. Before, the package dropped it.
- The closures of `Rule::when()` run once per rule key, as in Laravel. Before,
  they could run once per item and again on the full path. In `RuleSet`, the
  closures of `Rule::requiredIf()`, `Rule::excludeIf()` and
  `Rule::prohibitedIf()` run once per field. A `Rule::when()` closure in
  `RuleSet` gets the data as Laravel's validator has it: a dot or an asterisk
  in a data key is replaced by a placeholder.
- The closures of `Rule::requiredIf()`, `Rule::excludeIf()` and
  `Rule::prohibitedIf()` run once per field and in the order of Laravel, in
  `FluentValidator`, in `RuleSet` and in a form request. This includes a field
  that an exclude rule removes. Before, they could run twice for each field in
  a form request that failed, ran less often for a removed field, and ran in
  another order. When code reads the rules or runs the validator again, these
  closures and those of `Rule::when()` do not run again, as in Laravel.
- When code runs the validator of a `RuleSet::check()` that passed again, all
  rules run, as in Laravel. Before, no rule ran, so a change such as an
  `after()` hook or `ensureExponentWithinAllowedRangeUsing()` had no effect.
- After `setAttributeNames()`, `setData()` no longer brings back the labels of
  the rules, as in Laravel. This applies to `FluentValidator`, to the validator
  of `RuleSet::check()` and to the validator of a form request. Before, the
  messages for the new data used the labels again.

## Upgrading to 1.56 from 1.55

### Results that now match Laravel

Each change below closes a difference with Laravel's own validator. Data that
passed before can now fail, and a rule with a mistake can now throw. Code that
needs the old result must change.

- `FluentRule` objects in Laravel's own `validator()`: `accepted()`,
  `declined()` and custom implicit rules fail on an absent field, and
  `accepted()->nullable()` fails on `null`. A required child of an absent
  `children()` parent fails.
- `date_equals` compares as Laravel does, and the date rules use the time that
  `Carbon::setTestNow()` sets.
- A rule that names a field with more asterisks than its own key throws a
  `ValueError` when it runs, for example `same:items.*.subs.*.code` on
  `items.*.code`.
- In a dependent rule on an item field, an asterisk in a value becomes the key
  of the item, `%%` reads as `%`, and a single `%` throws a `ValueError`.
- On Laravel before 12.77 or 13.47, `FluentValidator` and form requests no
  longer exclude a field with a dot or an asterisk in its data key before
  Laravel runs. They give the result of the installed Laravel version.
- `hasRule()` gives `true` for a field that an exclude rule removes.

### Form requests with custom rules or a hook

- The custom rules of a form request run when the request validates, not when
  Laravel makes the validator. A failing request runs each custom rule once.
- A form request with a `withValidator()` or `after()` method now validates with
  `RuleSet` first. A hook that validates first, for example with `fails()`,
  shows only the last message of a custom rule whose message changes between the
  two runs. Laravel shows both.
- In such a hook, the `customMessages` and `customAttributes` properties do not
  hold the messages and labels of `FluentRule` objects until the data fails. Use
  `getDisplayableAttribute()`, `setCustomMessages()` and `setAttributeNames()`.

## Upgrading to 1.55 from 1.54

### The validator gives the rules of excluded fields back, as Laravel does

The validators of the package remove the rules of a field that `exclude_if` or
`exclude_unless` excludes before they run. These validators now treat those rules
as Laravel does:

- Before the run, `getRules()` and `getRulesWithoutPlaceholders()` give the rules
  of the excluded fields too. Before, they gave only the rules that were left.
  This applies to `FluentValidator` and to the validator of a form request with
  `HasFluentRules`.
- A rule that `sometimes()` or `addRules()` adds to an excluded field no longer
  runs, before or after the run. This also applies to the validator of
  `RuleSet::check()`.
- `setData()` before the run gives every rule back, so an exclude rule that does
  not apply to the new data no longer removes the field.

Code that counts the rules before the run needs a change. Other code needs no
change.

## Upgrading to 1.54 from 1.53

### `RuleSet::failOnUnknownFields()` works as in Laravel's form requests

`failOnUnknownFields()` now gives the same errors as `failOnUnknownFields()` of
Laravel's form requests:

- The rules run too. The errors of unknown fields come after the errors of the
  rules, also with `stopOnFirstFailure()`. Before, the rule set reported only the
  unknown fields.
- The message is the `prohibited` line of the validation translations, with the
  key of the field. Custom messages, such as `role.prohibited`, and custom
  attribute names no longer apply to it. Change the `prohibited` line to change
  the message.
- `password_confirmation` is known when `password` has a rule. `_token` and
  `_method` are never unknown.
- An unknown field that holds an empty array, or that has a dot in its key, such
  as `a.b`, now fails too.
- For a `Request`, only the body is checked, not the query string.

Code that reads only the errors of unknown fields, or that sets a custom message
for them, needs a change. Other code needs no change.

## Upgrading to 1.33 from 1.32

### `HasFluentRules` now declares a `rules()` method

So a request that defines only `schema()` can still call `->rules()` (it returns
the builder's output), the `HasFluentRules` trait now declares:

```php
public function rules(): array|RuleSet
```

A `rules()` you define yourself still takes precedence, but its signature must be
compatible with the trait's, or PHP raises a "Declaration must be compatible"
fatal:

- `public function rules(): array` — no change (Laravel's default).
- `public function rules(): RuleSet` — no change.
- An untyped `public function rules()` — add a return type (`: array` or `: RuleSet`).
- A non-`public` `rules()` — make it `public`.

Most requests need no change.

## Upgrading to 1.28 from 1.27

### Laravel 11 support dropped

The supported framework constraint narrowed from
`illuminate/* ^11.0||^12.0||^13.0` to `^12.0||^13.0`. Every Laravel 11 release is
flagged by Packagist security advisories with no advisory-free patch — Composer's
advisory policy refuses to install any of them, so the package can no longer be
resolved or tested against Laravel 11.

**If you are on Laravel 12 or 13:** this is a drop-in update.

```bash
composer update sandermuller/laravel-fluent-validation
```

**If you are still on Laravel 11:** upgrade your application to Laravel 12 or
later first (see the [Laravel upgrade guide](https://laravel.com/docs/upgrade)),
then update this package. Laravel 11 is past security support; staying on it is
not a secure option regardless of this package.

No runtime code or public API changed in 1.28 — only the framework constraint.
