<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the fields below an attribute with an exclude rule. Laravel removes
 * the data and rules of such a field when its loop reaches the field below
 * the excluded attribute, so a condition on it depends on the rule order.
 *
 * @internal Implementation detail of the exclude pre-evaluation.
 */
final class ExcludeRuleParents
{
    /** @var array<string, bool> */
    private array $mayExclude = [];

    /**
     * @param  array<array-key, mixed>  $rules
     */
    public function __construct(private readonly array $rules) {}

    public function areAbove(string $field): bool
    {
        for ($path = $field; ($dot = strrpos($path, '.')) !== false;) {
            $path = substr($path, 0, $dot);

            if ($this->mayExclude[$path] ??= isset($this->rules[$path]) && ExcludeRuleFinder::canExclude([$this->rules[$path]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The excluded attributes that no rule reads, and that have no attribute
     * below them that a rule reads. Laravel removes the rules of an excluded
     * attribute after its loop, so a dependent rule still reads them, such as
     * the `boolean` that `required_if` reads.
     *
     * @param  array<string, true>  $excluded
     * @param  array<string, mixed>  $referenced  the attributes whose rules a dependent rule reads
     * @return array<string, true>
     */
    public static function withoutReferenced(array $excluded, array $referenced): array
    {
        $excluded = array_diff_key($excluded, $referenced);

        foreach ($excluded === [] ? [] : array_keys($referenced) as $attribute) {
            for ($path = (string) $attribute; ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);
                unset($excluded[$path]);
            }
        }

        return $excluded;
    }
}
