<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Tests\Fixtures\OlderRule;

// =========================================================================
// The text of a rule object does not hold its query closures, and the text of
// the application's own rule object is not the rule. So such an object must
// reach Laravel as an object, or the rule accepts what it must reject.
// =========================================================================

final class TextualRejectingRule implements Stringable, ValidationRule
{
    public function __toString(): string
    {
        return 'string';
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $fail('The value is not allowed.');
    }
}

beforeEach(function (): void {
    config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);

    Schema::create('members', static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
        $table->string('team');
    });

    DB::table('members')->insert([['email' => 'own@example.com', 'team' => '1'], ['email' => 'other@example.com', 'team' => '2']]);
});

/**
 * Constraints that keep only the rows of team 1.
 *
 * @return array<string, Closure(Exists|Unique): mixed>
 */
function teamConstraints(): array
{
    return [
        'a closure' => static fn (Exists|Unique $rule) => $rule->where(static fn (Builder $query) => $query->where('team', '1')),
        'whereIn' => static fn (Exists|Unique $rule) => $rule->whereIn('team', ['1']),
        'whereNotIn' => static fn (Exists|Unique $rule) => $rule->whereNotIn('team', ['2']),
        'a value' => static fn (Exists|Unique $rule) => $rule->where('team', '1'),
    ];
}

it('keeps the constraint of a database rule on a fluent email rule', function (string $constraint, string $key): void {
    $constrain = teamConstraints()[$constraint];
    $data = static fn (string $email): array => ['email' => $email, 'items' => [['email' => $email]], 'emails' => [$email]];

    assertEntryPointParity([$key => FluentRule::email()->required()->exists('members', 'email', $constrain)], $data('own@example.com'), passes: true);
    assertEntryPointParity([$key => FluentRule::email()->required()->exists('members', 'email', $constrain)], $data('other@example.com'), passes: false);
    assertEntryPointParity([$key => FluentRule::email()->required()->unique('members', 'email', $constrain)], $data('own@example.com'), passes: false);
    assertEntryPointParity([$key => FluentRule::email()->required()->unique('members', 'email', $constrain)], $data('other@example.com'), passes: true);
})->with(array_keys(teamConstraints()))->with(['email', 'items.*.email', 'emails.*']);

it('keeps the constraint of a database rule on an item field with an exclude rule', function (string $constraint, array|string $exclude): void {
    $constrain = teamConstraints()[$constraint];
    $exists = Rule::exists('members', 'email');
    $unique = Rule::unique('members', 'email');
    $constrain($exists);
    $constrain($unique);
    $data = static fn (string $email): array => ['items' => [['type' => 'person', 'email' => $email], ['type' => 'none', 'email' => 'nobody']]];

    assertEntryPointParity(['items' => 'required|array', 'items.*.email' => [$exclude, 'string', $exists]], $data('own@example.com'), passes: true);
    assertEntryPointParity(['items' => 'required|array', 'items.*.email' => [$exclude, 'string', $exists]], $data('other@example.com'), passes: false);
    assertEntryPointParity(['items' => 'required|array', 'items.*.email' => [$exclude, 'string', $unique]], $data('own@example.com'), passes: false);
    assertEntryPointParity(['items' => 'required|array', 'items.*.email' => [$exclude, 'string', $unique]], $data('other@example.com'), passes: true);
})->with(array_keys(teamConstraints()))->with([
    'exclude_if' => ['exclude_if:items.*.type,none'],
    'exclude_unless as a tuple' => [['exclude_unless', 'items.*.type', 'person']],
]);

it('runs a custom rule object that has a text', function (array $rules): void {
    assertEntryPointParity(stringKeyed($rules), ['email' => 'own@example.com', 'items' => [['type' => 'person', 'email' => 'own@example.com']]], passes: false);
})->with([
    'on a fluent email rule' => [['email' => FluentRule::email()->rule(new TextualRejectingRule())]],
    'an older rule class on a fluent email rule' => [['email' => FluentRule::email()->rule(new OlderRule(static fn (): bool => false))]],
    'on an item field with an exclude rule' => [['items' => 'required|array', 'items.*.email' => ['exclude_if:items.*.type,none', new TextualRejectingRule()]]],
    'an older rule class on an item field with an exclude rule' => [['items' => 'required|array', 'items.*.email' => ['exclude_if:items.*.type,none', new OlderRule(static fn (): bool => false)]]],
]);

it('keeps a rule with a pipe on a fluent email rule as one rule', function (): void {
    assertEntryPointParity(['email' => FluentRule::email()->rule('regex:/^(own|other)@/')], ['email' => 'own@example.com'], passes: true);
    assertEntryPointParity(['email' => FluentRule::email()->rule('regex:/^(own|other)@/')], ['email' => 'nobody@example.com'], passes: false);
});
