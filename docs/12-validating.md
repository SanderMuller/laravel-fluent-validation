# Validating with a RuleSet

`validate()` throws `ValidationException` on failure. `check()` returns the outcome as data. Both take an `array` or an `Illuminate\Http\Request`; passing the request satisfies static-analysis rules that flag unsafe input access. The options below chain before either call.

## Errors-as-data with `check()`

For import pipelines, batch jobs, and any flow where an exception is the wrong control structure. Returns an immutable `Validated`:

```php
use SanderMuller\FluentValidation\RuleSet;

foreach ($rows as $row) {
    $result = RuleSet::from($rules)->check($row);

    if ($result->fails()) {
        Log::warning('row rejected', $result->errors()->all());
        continue;
    }

    $safe = $result->safe();        // ValidatedInput, gives you ->only(), ->except(), ->collect(), ->file(), ->files(), ->nullableString(), ->nullableInteger(), ->nullableBoolean()
    $array = $result->validated();  // plain array (throws if the result failed)
    insert_row($safe->all());
}
```

| Method                 | Returns             | Description                                                                          |
|------------------------|---------------------|--------------------------------------------------------------------------------------|
| `->passes()`           | `bool`              | Did validation pass?                                                                 |
| `->fails()`            | `bool`              | Inverse of `passes()`                                                                |
| `->errors()`           | `MessageBag`        | All validation errors (empty bag on success)                                         |
| `->firstError($field)` | `?string`           | First error message for a field, or `null`                                           |
| `->validated()`        | `array`             | Validated data; throws `ValidationException` if it failed                            |
| `->safe()`             | `ValidatedInput`    | Same data as `validated()`, wrapped for `->only()`/`->except()`/`->collect()` access |
| `->validator()`        | `ValidatorContract` | The validator that ran, for `->failed()`, `->invalid()` and other reads              |

`safe()` returns the package's `ValidatedInput`, a subclass of Laravel's. A form request that uses `HasFluentRules` returns the same class from `$request->safe()`. It adds:

- `->file($key)`: the `UploadedFile`, or the default when that is a file, or `null`. Laravel 13.3 has `->file()` too; the subclass gives it to older versions.
- `->files($key)`: a list of the `UploadedFile`s under the key.
- `->nullableString($key)`: the value as a plain string, or the default (`null` unless you pass one) when it is missing, blank, or not a string or number. Numbers are cast to strings. Unlike `->string()`, which wraps `null` in a `Stringable`, it returns `?string`.
- `->nullableInteger($key)`: `->integer($key)` for a filled value, and the default otherwise. `->integer()` gives `0` for a blank field.
- `->nullableBoolean($key)`: `->boolean($key)` for a filled value, and the default otherwise. `->boolean()` gives `false` for a blank field, so it cannot tell "not set" from `false`.

`check()` runs the same engine as `validate()` (fast-check closures, wildcard expansion, batched DB queries) and wraps the outcome rather than re-parsing.

## Rejecting unknown fields

`failOnUnknownFields()` rejects input keys that don't match any rule in the set, as `failOnUnknownFields()` of Laravel's form requests does. If someone sends `role` when you only defined `name` and `email`, validation fails:

```php
$validated = RuleSet::from([
    'name'  => FluentRule::string()->required(),
    'email' => FluentRule::email()->required(),
])->failOnUnknownFields()->validate($request->all());
// Input: ['name' => 'John', 'email' => 'john@example.com', 'role' => 'admin']
// → ValidationException: "The role field is prohibited."
```

Wildcard arrays are checked too: `items.0.hack` fails if only `items.*.name` is defined. As in Laravel:

- the errors of unknown fields come after the errors of the rules
- `password_confirmation` is known when `password` has a rule
- `_token` and `_method` are never unknown
- for a `Request`, only the body is checked, not the query string

The message is the `prohibited` line of your validation translations. Custom messages and attribute names do not apply to it.

> [!TIP]
> For form requests, Laravel 13.4+ has a native `#[FailOnUnknownFields]` attribute that works automatically with `HasFluentRules`, also for `each()` and `children()`.

## Silently dropping unknown fields

`validated()` leaves out the keys no rule validates, as Laravel does: unknown top-level keys, and unknown keys in arrays declared with `children()`, `each()` or dotted keys. An app can keep the keys in arrays with Laravel's `Validator::includeUnvalidatedArrayKeys()`. `dropUnknownFields()` leaves them out even then:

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

When both are set, `failOnUnknownFields()` wins.

## Stopping on first failure

`stopOnFirstFailure()` bails after the first field error. If the file upload fails, the 500 `exists` queries for items never run:

```php
$validated = RuleSet::from([
    'file'   => FluentRule::file()->required()->max('10mb'),
    'items'  => FluentRule::array()->required()->each([
        'sku' => FluentRule::string()->required()->exists('products', 'sku'),
    ]),
])->stopOnFirstFailure()->validate($request->all());
```

The same applies inside wildcard arrays. If the first item fails, the rest are skipped.

## Named error bags (`withBag`)

`->withBag($name)` sets the error bag of the thrown `ValidationException`, for pages with more than one form:

```php
RuleSet::from([
    'current_password' => FluentRule::string()->required()->currentPassword(),
    'password'         => FluentRule::string()->required()->min(12),
])
    ->withBag('updatePassword')
    ->validate($input);
```

It works like Laravel's `validateWithBag()`. `check()` does not throw, so the bag does not apply to it.
