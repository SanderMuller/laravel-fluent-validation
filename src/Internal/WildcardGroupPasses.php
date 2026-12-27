<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationRuleParser;

/**
 * Builds the per-item validation passes of the wildcard groups.
 *
 * @internal Implementation detail of `EngineRules`.
 *
 * @phpstan-type GroupPass array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, string>, 3: bool, 4: list<string>, 5: ItemMessageSources}
 */
final class WildcardGroupPasses
{
    /**
     * The per-item passes of each group that has items, or null when a group
     * needs full expansion.
     *
     * @param  array<string, array<string, mixed>>  $wildcardGroups  {@see ReadableRules}
     * @param  array<string, array<string, mixed>>  $sourceGroups  the groups before the compile step, with the labels and messages of fluent rules
     * @param  array<string, mixed>  $topRules  {@see ReadableRules}
     * @param  array<string, array<string, mixed>>  $uncoveredGroups  {@see WildcardValidatedData::uncovered()}
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, list<GroupPass>>|null
     */
    public static function forGroups(array $wildcardGroups, array $sourceGroups, array $topRules, array $uncoveredGroups, array $data, array $messages, array $attributes, bool $stopOnFirstFailure, bool $dropUnknownFields): ?array
    {
        if (TopLevelValidation::mayExcludeEscapedKey($topRules)) {
            return null;
        }

        $groupPasses = [];

        foreach ($wildcardGroups as $parent => $groupRules) {
            $items = data_get($data, $parent);

            if (! is_array($items) || $items === []) {
                continue;
            }

            // Per-item validators can't strip cross-item unknown keys.
            $passes = $dropUnknownFields || self::needsMoreThanItem($groupRules, $parent, $items, $data, $topRules, $uncoveredGroups)
                ? null
                : self::for($groupRules, $sourceGroups[$parent], $parent, $messages, $attributes, $data, $stopOnFirstFailure);

            if ($passes === null) {
                return null;
            }

            $groupPasses[$parent] = $passes;
        }

        return $groupPasses;
    }

    /**
     * The per-item passes of a group, or null when the group needs full
     * expansion. A rule on `items.*` validates the item itself, so a group
     * with that rule and field rules runs it in a pass of its own. Laravel
     * links the two only through an exclude rule on the item, a reference
     * from the item rule to a field, and stopOnFirstFailure; the group then
     * needs full expansion.
     *
     * @param  array<string, mixed>  $groupRules
     * @param  array<string, mixed>  $sourceRules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>  $data
     * @return list<GroupPass>|null
     */
    private static function for(array $groupRules, array $sourceRules, string $parent, array $messages, array $attributes, array $data, bool $stopOnFirstFailure): ?array
    {
        $passes = [];

        if (! isset($groupRules['*']) || count($groupRules) === 1) {
            $passes[] = self::groupPass($groupRules, $sourceRules, $parent, $messages, $attributes);
        } else {
            $itemRule = ['*' => $groupRules['*']];

            if ($stopOnFirstFailure || ExcludeRuleFinder::canExclude($itemRule) || OutsideItemReferences::fromItemRule($itemRule, $data)) {
                return null;
            }

            $fieldRules = array_diff_key($groupRules, $itemRule);
            $fieldMessages = ItemAttributeNames::fieldPassMessages($messages, $parent, array_map(strval(...), array_keys($fieldRules)), self::ruleNames($itemRule['*']));

            if ($fieldMessages === null) {
                return null;
            }

            $passes[] = self::groupPass($itemRule, $sourceRules, $parent, $messages, $attributes);
            $passes[] = self::groupPass($fieldRules, $sourceRules, $parent, $fieldMessages, $attributes, $messages);
        }

        foreach ($passes as [$itemRules]) {
            if (self::requiresFullExpansion($itemRules)) {
                return null;
            }
        }

        return $passes;
    }

    /**
     * Does a group need more than the data of one item? Per-item validators
     * cannot read fields outside the item, find a rule of a named field under
     * another key, skip the rules below an attribute that a top-level exclude
     * rule removes inside an item, or report the fields an exclude rule
     * removed. They also read an item key with a dot or an asterisk in another
     * way than Laravel.
     *
     * @param  array<string, mixed>  $groupRules
     * @param  array<array-key, mixed>  $items
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $topRules  compiled
     * @param  array<string, array<string, mixed>>  $uncoveredGroups  {@see WildcardValidatedData::uncovered()}
     */
    private static function needsMoreThanItem(array $groupRules, string $parent, array $items, array $data, array $topRules, array $uncoveredGroups): bool
    {
        return WildcardValidatedData::excludesFields($uncoveredGroups, $parent)
            || TopLevelValidation::mayExcludeInsideItem($topRules, $parent)
            || DottedItemKeys::exist($items, array_map(strval(...), array_keys($groupRules)))
            || OutsideItemReferences::exist($groupRules, $parent, $data, $topRules)
            || OtherKeyReads::fromTopRules($topRules, $groupRules, $parent);
    }

    /**
     * The snake-case names of the string and tuple rules in a rule, as
     * message keys name them.
     *
     * @return list<string>
     */
    private static function ruleNames(mixed $rule): array
    {
        $parts = is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : []);
        $names = [];

        foreach ($parts as $part) {
            if (is_string($part) || is_array($part)) {
                $name = ValidationRuleParser::parse($part)[0];
                $names[] = is_string($name) ? Str::snake($name) : '';
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $groupRules
     * @param  array<string, mixed>  $sourceRules  the rules of the group before the compile step
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, string>|null  $callerMessages  the messages before the field pass left some out
     * @return GroupPass
     */
    private static function groupPass(array $groupRules, array $sourceRules, string $parent, array $messages, array $attributes, ?array $callerMessages = null): array
    {
        $isScalar = array_keys($groupRules) === ['*'];

        // Compiled rules have no labels or per-rule messages, so the metadata
        // comes from the source rules, which have the same field keys.
        $metadataRules = $isScalar ? ['_v' => $sourceRules['*']] : array_intersect_key($sourceRules, $groupRules);
        [$itemRules, $references] = $isScalar ? self::rewriteRulesForPerItem(['_v' => $groupRules['*']], $parent, '_v.') : self::rewriteRulesForPerItem($groupRules, $parent);
        $itemNames = [...array_map(strval(...), array_keys($metadataRules)), ...$references];

        [$ruleMessages, $ruleAttributes] = RuleMetadata::extract($metadataRules);
        $sources = new ItemMessageSources($parent, $callerMessages ?? $messages, $attributes, $ruleMessages, $ruleAttributes);
        $itemMessages = ItemAttributeNames::relativeToItem($messages, $parent, $isScalar) + ItemNames::withoutTopLevelKeys($messages, $itemNames, $parent, areMessages: true) + $ruleMessages;
        $itemAttributes = ItemAttributeNames::relativeToItem($attributes, $parent, $isScalar) + ItemNames::withoutTopLevelKeys($attributes, $itemNames, $parent, areMessages: false) + $ruleAttributes;

        return [$itemRules, $itemMessages, $itemAttributes, $isScalar, $references, $sources];
    }

    /**
     * Rewrite wildcard field references to item-relative paths so per-item
     * validation works. Transforms:
     *   ['exclude_unless', 'items.*.type', 'chapter'] → ['exclude_unless', 'type', 'chapter']
     *   'gte:items.*.start_time' → 'gte:start_time'
     *
     * Also returns the item-relative fields that the rewrite produced.
     *
     * @param  array<string, mixed>  $groupRules
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function rewriteRulesForPerItem(array $groupRules, string $parent, string $itemPrefix = ''): array
    {
        $rewriter = new WildcardReferenceRewriter($parent . '.*.', $itemPrefix);
        $rewritten = [];

        foreach ($groupRules as $field => $rule) {
            $rewritten[$field] = $rewriter->rewrite($rule);
        }

        return [$rewritten, $rewriter->rewrittenFields()];
    }

    /** @param  array<string, mixed>  $compiledRules */
    private static function requiresFullExpansion(array $compiledRules): bool
    {
        // Cross-item rules like distinct need full expansion to compare across items.
        // Nested wildcards (chapters.*.title) are fine — the per-item validator
        // handles them within each item's scope. So is an exclude rule, unless a
        // rule that can fail comes before it: only Laravel runs those in order.
        // The closure of Rule::forEach() and the WholeDataRules read all of the data.
        $wholeDataRules = new WholeDataRules();

        foreach ($compiledRules as $compiledRule) {
            if ($compiledRule instanceof CompilableRules || $wholeDataRules->existIn($compiledRule)) {
                return true;
            }

            if (is_array($compiledRule) ? self::listNeedsLaravel($compiledRule) : is_string($compiledRule) && self::stringNeedsLaravel($compiledRule)) {
                return true;
            }
        }

        return ExcludedParentReads::existIn($compiledRules);
    }

    private static function stringNeedsLaravel(string $rule): bool
    {
        return str_contains($rule, 'distinct') || (str_contains($rule, '|exclude_') && ExcludeConditionExtractor::followsOtherRule($rule));
    }

    /**
     * Does a rule list hold `distinct`, also as a tuple such as
     * `['distinct', 'strict']`, or an exclude rule after a rule that can
     * fail? Only a list with an exclude rule after its first rule takes the
     * exact test.
     *
     * @param  array<array-key, mixed>  $rules
     */
    private static function listNeedsLaravel(array $rules): bool
    {
        $excludesLater = false;
        $marker = '|exclude_';

        foreach ($rules as $part) {
            $isTuple = is_array($part);
            $name = $isTuple ? $part[0] ?? null : $part;

            if (is_string($name)) {
                if ($isTuple ? strtolower(trim($name)) === 'distinct' : str_contains($name, 'distinct')) {
                    return true;
                }

                $excludesLater = $excludesLater || str_contains($name, $marker);
            }

            $marker = 'exclude_';
        }

        return $excludesLater && ExcludeConditionExtractor::followsOtherRule($rules);
    }
}
