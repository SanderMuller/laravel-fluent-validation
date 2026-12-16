<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The full path of the wildcard item under validation, such as `items.0`, for
 * the fast checks that run a custom rule. A check gets only the item. Without
 * a parent, the fields are top-level fields.
 *
 * It also keeps the errors of the custom rules that ran on the item. Laravel
 * validates an item that fails, and takes those errors, see
 * {@see ItemFieldRule}. A second run could give another result, for example
 * for a rule that uses up a token.
 *
 * @internal Implementation detail of `ItemRulePlan`, `ItemValidator`, `TopLevelValidation`, `CustomRuleFastCheck` and `MemoizingValidator`.
 *
 * @phpstan-type RuleErrors list<array{string|null, PotentiallyTranslatedString}>
 */
final class ItemPath
{
    public string $parent = '';

    public int|string $index = '';

    /** @var array<string, RuleErrors> by object id and field path, for the item */
    private array $errors = [];

    private int|string $errorsOf = '';

    public function __construct(private readonly bool $isScalar = false) {}

    /** The full path of a field of the item, or of the item itself when it is a scalar. */
    public function of(string $field): string
    {
        if ($this->parent === '') {
            return $field;
        }

        $item = $this->parent . '.' . $this->index;

        return $this->isScalar ? $item : $item . '.' . $field;
    }

    /** Does a value pass a custom rule? The rule runs once for a field of the item. */
    public function passes(ValidationRule $rule, string $field, mixed $value): bool
    {
        if ($this->errorsOf !== $this->index) {
            $this->errors = [];
            $this->errorsOf = $this->index;
        }

        $path = $this->of($field);
        $key = spl_object_id($rule) . ' ' . $path;

        return ($this->errors[$key] ??= $this->run($rule, $path, $value)) === [];
    }

    /**
     * The errors of a custom rule on the field with this full path, or null
     * when the rule did not run.
     *
     * @return RuleErrors|null
     */
    public function errors(object $rule, string $path): ?array
    {
        return $this->errorsOf === $this->index ? $this->errors[spl_object_id($rule) . ' ' . $path] ?? null : null;
    }

    /**
     * @return RuleErrors
     */
    private function run(ValidationRule $rule, string $path, mixed $value): array
    {
        $errors = [];

        $rule->validate($path, $value, static function (string $attribute, ?string $message = null) use (&$errors): PotentiallyTranslatedString {
            $error = new PotentiallyTranslatedString($message ?? $attribute, Container::getInstance()->make(Translator::class));
            // With one argument, that is the message for the field itself.
            $errors[] = [$message === null ? null : $attribute, $error];

            return $error;
        });

        return $errors;
    }
}
