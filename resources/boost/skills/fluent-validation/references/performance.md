# Performance Reference

## The Problem

Laravel's wildcard validation (`items.*.name`) has O(n²) performance for large arrays due to `explodeWildcardRules()` and `shouldBeExcluded()` scanning.

## Optimization (automatic via HasFluentRules)

The `HasFluentRules` trait (and `FluentFormRequest`) applies six optimizations automatically:

| Optimization | What it does | Speedup |
|---|---|---|
| **RuleSet first** | Validates the request with RuleSet's per-item engine; a pass uses that result, a failure validates again on the full path for Laravel's messages | Up to about 125x for simple rules |
| **O(n) wildcard expansion** | `WildcardExpander` replaces Laravel's O(n²) approach | ~20% for large arrays |
| **Per-attribute fast-checks** | Pure PHP closures skip Laravel for valid items (rules listed below) | Skips Laravel for valid items when RuleSet first does not apply |
| **Partial fast-check** | Fast-checkable fields use PHP, non-eligible fields go through Laravel | About 2x with custom Rule objects when RuleSet first does not apply |
| **Batched DB validation** | `exists`/`unique` rules batched | N queries → 1 to 3 queries |
| **Rule-parse memoization** | Caches Laravel's rule-string parsing worker-wide; residual slow-path rules parse once instead of per probe and per item | ~2x on the slow-path residual |

Fast-checked rules: `required`, `prohibited`, `filled`, `present`, `missing`, `array` with keys, `string`, `numeric`, `integer`, `boolean`, `date`, `email` (not with `dns`), `url`, `ip`, `ipv4`, `ipv6`, `mac_address`, `json`, `timezone`, `hex_color`, `ascii`, `encoding`, `list`, `uuid`, `ulid`, `alpha`, `alpha_dash`, `alpha_num`, `accepted`, `declined`, `min`, `max`, `between`, `size`, `digits`, `digits_between`, `min_digits`, `max_digits`, `decimal`, `multiple_of`, `in`, `not_in`, `regex`, `not_regex`, `starts_with`, `doesnt_start_with`, `ends_with`, `doesnt_end_with`, `lowercase`, `uppercase`, `contains`, `doesnt_contain`, `required_array_keys`, `date_format`, and `after`, `after_or_equal`, `before`, `before_or_equal`, `date_equals` with a literal date, `required_with`, `required_without`, `required_with_all`, `required_without_all`. A `distinct` rule costs one comparison of the column when all values differ.

The presence-conditional family (`required_with*` / `required_without*`) is fast-checkable in two ways: (1) the per-item closure handles simple dependent field names directly; (2) when a dependent field uses a dotted path (`required_without:profile.birthdate`), the conditional is evaluated against the item data and rewritten to plain `required` (or dropped when inactive) before the closure compiles. The rewrite is skipped when a custom message exists for the original rule name, so `{field}.required_without` overrides still fire.

### Batched database validation (N+1 prevention)

`exists` and `unique` rules on wildcard arrays are automatically batched: one query reads the values of all items, also for fields in a nested list. 500 items with `exists('products', 'id')` fire 1 query, not 500. With more than 25 distinct values, a second or third query can follow for values that have no identical text in the table.

**What's batched:** Simple `exists('table', 'column')` and `unique('table', 'column')` rules, including those with scalar `where()` clauses (e.g., `->exists('subjects', 'id', fn ($r) => $r->where('video_id', $id))`), and the same string rules (`exists:subjects,id,video_id,5`, `unique:users,email,1`). Fields that run the same query with the same rule type share one batched query. Each different query (other `where()` clauses, connection or ignored id) gets its own.

**What's NOT batched (falls through to per-item):** Rules with closure callbacks (`->where(fn ($q) => ...)`), rules without an explicit column, rules with more than one `where()` on the same column, (on newer Laravel releases) rules with a literal `where()` value of `NULL`, `NOT_NULL` or one starting with `!`, and (on older Laravel releases) rules with a JSON path column (`meta->code`). A string rule also runs per item with a model class as the table, or an ignored id that is `0` or comes from the data (`[id]`). Above `BatchDatabaseChecker::$maxValuesPerGroup` (default `10_000`) distinct values, a query runs once per item, as Laravel does.

The database compares the values, so collations and column types give the same result as Laravel's own query. When the database rejects a batch, for example PostgreSQL for a value that a custom rule rejects, the rule runs one query per item. The batching is transparent — error messages, custom messages, `validated()` output, and `ignore()` on unique rules all work unchanged. Uses `useWritePdo()` to match Laravel's native verifier behavior in read/write split setups.

```php
use SanderMuller\FluentValidation\HasFluentRules;

class ImportRequest extends FormRequest
{
    use HasFluentRules;

    public function rules(): array
    {
        return [
            'items' => FluentRule::array()->required()->each([...]),
        ];
    }
}
```

### Benchmarks

| Scenario | With HasFluentRules |
|---|---|
| 500 items, simple rules | about 139x faster than native |
| 1000 orders × 5 nested line items | about 135x |
| 100 items, 47 conditional fields | about 67x |
| 100 items, field-ref dates | about 19x |
| 50 items, custom Rule objects | about 9x |
| 200 items, exists rule | 200 queries → 1 query |

### RuleSet::validate() (inline validation)

For validation outside FormRequests. Applies the same optimizations with an additional per-item approach (reuses one small validator per item instead of one giant validator).

```php
$validated = RuleSet::from([...])->validate($request->all());
```

## Custom Validator Subclasses

Extend `FluentValidator` instead of `Illuminate\Validation\Validator`. It handles the full pipeline automatically:

```php
use SanderMuller\FluentValidation\FluentValidator;

class JsonImportValidator extends FluentValidator
{
    public function __construct(array $data, protected ?User $user = null)
    {
        parent::__construct($data, $this->buildRules());
    }
}
```

Resolves translator, presence verifier, calls `prepare()`, sets implicit attributes. For manual control, use `RuleSet::from($rules)->prepare($data)`, which returns a `PreparedRules` DTO.

## RuleSet API

- `RuleSet::from([...])` — create from array
- `RuleSet::make()->field(...)` — fluent builder
- `->merge($ruleSetOrArray)` — merge rules
- `->when($cond, $callback)` / `->unless(...)` — conditional fields
- `->prepare($data)` — expand + extract metadata + compile (returns `PreparedRules` DTO)
- `->toArray()` — flat rules with `each()` expanded
- `->validate($data, $messages?, $attributes?)` — validate with full optimization
- `->failOnUnknownFields()` — reject input keys not present in the rule set
- `->stopOnFirstFailure()` — stop validating after the first field fails
- `->expandWildcards($data)` — pre-expand without validating
- `RuleSet::compile($rules)` — compile to native Laravel format
- `RuleSet::compileToArrays($rules)` — compile to array format (`array<string, array<mixed>>`), useful for Livewire's `$this->validate()`
- `->dump()` — returns `{rules, messages, attributes}` for debugging
- `->dd()` — dumps and terminates
