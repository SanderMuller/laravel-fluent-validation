<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The messages of the caller that can match a lookup, in their order. Laravel
 * compares each key it looks up with every message. A message key without `*`
 * matches only the same key, so only those keys and the keys with `*` can
 * match.
 *
 * @internal Implementation detail of `MemoizingValidator`.
 */
final readonly class LocalMessageCandidates
{
    /** @var array<array-key, int> the position of each message key without `*` */
    private array $positions;

    /** @var array<int, array-key> each message key with `*`, by position */
    private array $patternKeys;

    /** @var list<array-key> */
    private array $keys;

    /**
     * @param  array<array-key, mixed>  $messages
     */
    public function __construct(public array $messages)
    {
        $positions = [];
        $patternKeys = [];
        $this->keys = array_keys($messages);

        foreach ($this->keys as $position => $key) {
            if (str_contains((string) $key, '*')) {
                $patternKeys[$position] = $key;
            } else {
                $positions[$key] = $position;
            }
        }

        $this->positions = $positions;
        $this->patternKeys = $patternKeys;
    }

    /**
     * @param  list<string>  $lookupKeys
     * @return array<array-key, mixed>
     */
    public function forKeys(array $lookupKeys): array
    {
        $keys = $this->patternKeys;

        foreach ($lookupKeys as $lookupKey) {
            if (isset($this->positions[$lookupKey])) {
                $keys[$this->positions[$lookupKey]] = $this->keys[$this->positions[$lookupKey]];
            }
        }

        ksort($keys);

        $candidates = [];

        foreach ($keys as $key) {
            $candidates[$key] = $this->messages[$key];
        }

        return $candidates;
    }
}
