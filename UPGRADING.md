# Upgrade Guide

This document describes breaking and constraint-affecting changes between
releases and the steps to adopt them. For the full per-release log, see
[CHANGELOG.md](CHANGELOG.md).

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
