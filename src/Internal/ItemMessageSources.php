<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The messages and attribute names of a wildcard group, keyed as Laravel
 * reads them for an item field: by the field's full path, such as
 * `items.0.mode`.
 *
 * @internal Implementation detail of `RuleSet`, read by `MemoizingValidator`.
 */
final readonly class ItemMessageSources
{
    /**
     * The caller's messages, then the messages of the item's rule objects
     * under the group's wildcard path, in the order Laravel reads them.
     *
     * @var array<string, mixed>
     */
    public array $messages;

    /** Whether a caller's message can differ between the items. */
    public bool $hasItemMessages;

    /**
     * @param  array<string, mixed>  $callerMessages  the caller's messages, with the top-level rule objects' messages
     * @param  array<string, string>  $attributes  the caller's attribute names, with the top-level rule objects' labels
     * @param  array<string, string>  $ruleMessages  the messages of the item's rule objects, keyed relative to the item
     * @param  array<string, string>  $ruleAttributes  the labels of the item's rule objects, keyed relative to the item
     */
    public function __construct(
        public string $parent,
        array $callerMessages,
        public array $attributes,
        array $ruleMessages,
        public array $ruleAttributes,
    ) {
        $messages = $callerMessages;

        foreach ($ruleMessages as $key => $message) {
            $messages[$this->wildcardKey($key, $parent)] ??= $message;
        }

        $this->messages = $messages;
        $this->hasItemMessages = array_filter(array_keys($callerMessages), $this->namesOneItem(...)) !== [];
    }

    /**
     * Whether a key can name one item of the group, such as
     * `items.1.name.required` or `*.1.name`, rather than every item.
     */
    public function namesOneItem(string $key): bool
    {
        if (str_starts_with($key, '*')) {
            return true;
        }

        return str_starts_with($key, $this->parent . '.') && ! str_starts_with(substr($key, \strlen($this->parent) + 1), '*');
    }

    private function wildcardKey(string $key, string $parent): string
    {
        if ($key === '_v' || str_starts_with($key, '_v.')) {
            return $parent . '.*' . substr($key, 2);
        }

        return $parent . '.*.' . $key;
    }
}
