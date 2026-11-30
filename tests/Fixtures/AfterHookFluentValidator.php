<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;

/**
 * The factory does not make it, so validated() keeps the rule order.
 */
final class AfterHookFluentValidator extends FluentValidator
{
    /** @var array<array-key, mixed>|null */
    public ?array $validatedInHook = null;

    /** @param  array<string, mixed>  $data */
    public function __construct(array $data)
    {
        parent::__construct($data, [
            'questions' => FluentRule::array()->each(FluentRule::field()->filled()),
            'items' => FluentRule::array()->each([
                'n' => FluentRule::integer()->required(),
            ]),
            'note' => FluentRule::string()->excludeIf('mode', 'skip'),
            'mode' => FluentRule::string()->nullable(),
            'translate_content' => FluentRule::boolean()->nullable(),
        ]);

        $this->after(function (): void {
            $this->validatedInHook = $this->validated();
        });
    }
}
