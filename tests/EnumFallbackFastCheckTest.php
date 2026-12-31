<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\PlayerActionType;
use SanderMuller\FluentValidation\Tests\Fixtures\PlayerHistoryFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\RemainingRulesProbe;
use SanderMuller\FluentValidation\Tests\Fixtures\RequiredPlayerHistoryFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\TestIntEnum;

// =========================================================================
// A form request that RuleSet does not validate first falls back to the
// optimized wildcard validator. Its fast checks cover Laravel's enum rule.
// =========================================================================

/**
 * @param  class-string<PlayerHistoryFormRequest>  $class
 * @param  array<array-key, mixed>  $data
 */
function playerHistoryRequest(string $class, array $data): PlayerHistoryFormRequest
{
    $request = $class::createFrom(Request::create('/test', 'PUT', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

    return $request;
}

function playerHistoryValidator(FormRequest $request): Validator
{
    $validator = (fn () => $this->getValidatorInstance())->call($request);

    if (! $validator instanceof Validator) {
        throw new RuntimeException('The form request made no Laravel validator.');
    }

    return $validator;
}

/**
 * Laravel gives the enum rule the validator only when its own loop
 * validates an action.
 */
function playerActionEnumRule(Validator $validator): Enum
{
    foreach ($validator->getRules() as $attribute => $rules) {
        if (str_ends_with((string) $attribute, '.action') && is_array($rules)) {
            foreach ($rules as $rule) {
                if ($rule instanceof Enum) {
                    return $rule;
                }
            }
        }
    }

    throw new RuntimeException('No enum rule on the action field.');
}

function enumRuleHasValidator(Enum $rule): bool
{
    return (fn (): bool => $this->validator !== null)->call($rule);
}

/**
 * @param  list<string>  $actions
 * @return array{history: list<array<string, mixed>>}
 */
function playerHistoryPayload(int $count, array $actions = ['play', 'pause', 'play', 'seek', 'mute', 'unmute', 'volume', 'pause', 'play', 'stop']): array
{
    $history = [];

    for ($i = 0; $i < $count; ++$i) {
        $action = $actions[$i % count($actions)];
        $row = [
            'action' => $action,
            'video_time' => $i * 0.123,
            'timestamp' => now()->unix() - 300 + $i + 0.125,
            'is_system_action' => false,
        ];

        if (in_array($action, ['seek', 'mute', 'unmute'], true)) {
            $row['is_playing'] = true;
        }

        if ($action === 'seek') {
            $row['seek_from'] = 1.234;
            $row['seek_to'] = 2.345;
        }

        if ($action === 'volume') {
            $row['volume'] = 32;
        }

        $history[] = $row;
    }

    return ['history' => $history];
}

/**
 * @param  class-string<PlayerHistoryFormRequest>  $class
 * @param  array<array-key, mixed>  $data
 * @return array<string, mixed>
 */
function playerHistoryRequestOutcome(string $class, array $data): array
{
    $request = playerHistoryRequest($class, $data);

    try {
        $request->validateResolved();
    } catch (ValidationException $validationException) {
        return ['errors' => $validationException->errors(), 'failed' => $validationException->validator->failed()];
    }

    return ['validated' => $request->validated()];
}

/**
 * @param  class-string<PlayerHistoryFormRequest>  $class
 * @param  array<array-key, mixed>  $data
 * @return array<string, mixed>
 */
function playerHistoryNativeOutcome(string $class, array $data): array
{
    $ruleSet = (new $class())->schema(new FluentSchema());
    $validator = validator($data, RuleSet::compile($ruleSet->flattenRules()));

    return $validator->fails()
        ? ['errors' => $validator->errors()->toArray(), 'failed' => $validator->failed()]
        : ['validated' => $validator->validated()];
}

it('passes the player history request in RuleSet first', function (): void {
    $validator = playerHistoryValidator(playerHistoryRequest(RequiredPlayerHistoryFormRequest::class, playerHistoryPayload(10)));

    expect($validator)->toBeInstanceOf(PrevalidatedValidator::class);
});

it('fast-checks the enum action of an item that no other field reads', function (): void {
    $validator = playerHistoryValidator(playerHistoryRequest(ProbedPlayerHistoryFormRequest::class, [...playerHistoryPayload(20, ['play', 'pause', 'stop', 'loop']), 'probe' => 'x']));

    expect($validator)->not->toBeInstanceOf(PrevalidatedValidator::class)
        ->and($validator->passes())->toBeTrue()
        ->and(enumRuleHasValidator(playerActionEnumRule($validator)))->toBeFalse();
});

/**
 * @param  list<string>  $attributes
 * @return list<string>
 */
function playerActionAttributes(array $attributes): array
{
    return array_values(array_filter($attributes, static fn (string $key): bool => $key === 'action' || str_ends_with($key, '.action')));
}

/** The probe reads the validator, so the request does not pass in RuleSet. */
final class ProbedPlayerHistoryFormRequest extends PlayerHistoryFormRequest
{
    public function schema(FluentSchema $rules): RuleSet
    {
        return parent::schema($rules)->field('probe', ['required', new RemainingRulesProbe()]);
    }
}

it('fast-checks each enum action that no active field reads, beside invalid and protected actions', function (): void {
    RemainingRulesProbe::$seen = [];
    $data = playerHistoryPayload(10);
    $data['history'][1]['action'] = 'rewind';
    $data['history'][3]['seek_from'] = 90000;
    $data['probe'] = 'x';
    $validator = playerHistoryValidator(playerHistoryRequest(ProbedPlayerHistoryFormRequest::class, $data));

    expect($validator)->not->toBeInstanceOf(PrevalidatedValidator::class)
        ->and($validator->passes())->toBeFalse()
        ->and(array_keys($validator->errors()->toArray()))->toBe(['history.1.action', 'history.3.seek_from'])
        // The seek_from of row 3 fails its check, and it reads the action of row 3.
        ->and(playerActionAttributes(RemainingRulesProbe::$seen))->toBe(['history.1.action', 'history.3.action']);
});

it('leaves an enum action to Laravel while a field that reads it is validated', function (): void {
    $data = playerHistoryPayload(3, ['seek']);
    $data['history'][1]['seek_to'] = -1;
    $validator = playerHistoryValidator(playerHistoryRequest(RequiredPlayerHistoryFormRequest::class, $data));

    expect($validator->passes())->toBeFalse()
        ->and(array_keys($validator->errors()->toArray()))->toBe(['history.1.seek_to'])
        ->and(enumRuleHasValidator(playerActionEnumRule($validator)))->toBeTrue();
});

it('fast-checks an enum action once the fields that read it pass their checks', function (): void {
    $validator = playerHistoryValidator(playerHistoryRequest(ProbedPlayerHistoryFormRequest::class, [...playerHistoryPayload(8, ['seek', 'mute', 'unmute', 'volume']), 'probe' => 'x']));

    expect($validator)->not->toBeInstanceOf(PrevalidatedValidator::class)
        ->and($validator->passes())->toBeTrue()
        ->and(enumRuleHasValidator(playerActionEnumRule($validator)))->toBeFalse();
});

it('leaves an unknown enum action to Laravel', function (): void {
    $data = playerHistoryPayload(4, ['play']);
    $data['history'][2]['action'] = 'rewind';
    $validator = playerHistoryValidator(playerHistoryRequest(RequiredPlayerHistoryFormRequest::class, $data));

    expect($validator->passes())->toBeFalse()
        ->and(enumRuleHasValidator(playerActionEnumRule($validator)))->toBeTrue()
        ->and(array_keys($validator->errors()->toArray()))->toBe(['history.2.action']);
});

/**
 * @return array<string, array<array-key, mixed>>
 */
function playerHistoryCases(): array
{
    $row = static fn (string $action, array $extra = []): array => [...playerHistoryPayload(1, [$action])['history'][0], ...$extra];
    $cases = [];

    foreach (PlayerActionType::cases() as $case) {
        $cases['action ' . $case->value] = ['history' => [$row($case->value)]];
    }

    $base = $row('play');
    $without = static function (string $field) use ($base): array {
        unset($base[$field]);

        return $base;
    };

    return $cases + [
        'missing history' => [],
        'null history' => ['history' => null],
        'empty history' => ['history' => []],
        'string history' => ['history' => 'play'],
        'missing action' => ['history' => [$without('action')]],
        'null action' => ['history' => [[...$base, 'action' => null]]],
        'empty action' => ['history' => [[...$base, 'action' => '']]],
        'blank action' => ['history' => [[...$base, 'action' => '   ']]],
        'unknown action' => ['history' => [[...$base, 'action' => 'rewind']]],
        'upper case action' => ['history' => [[...$base, 'action' => 'PLAY']]],
        'padded action' => ['history' => [[...$base, 'action' => ' play']]],
        'integer action' => ['history' => [[...$base, 'action' => 5]]],
        'zero action' => ['history' => [[...$base, 'action' => 0]]],
        'false action' => ['history' => [[...$base, 'action' => false]]],
        'array action' => ['history' => [[...$base, 'action' => ['play']]]],
        'extra field' => ['history' => [[...$base, 'extra' => 'x']]],
        'excluded fields on play' => ['history' => [[...$base, 'seek_from' => 'x', 'volume' => 'loud', 'email' => 'no']]],
        'seek without seek_to' => ['history' => [array_diff_key($row('seek'), ['seek_to' => true])]],
        'seek out of range' => ['history' => [$row('seek', ['seek_from' => 86401, 'seek_to' => -1])]],
        'seek at the limits' => ['history' => [$row('seek', ['seek_from' => 0, 'seek_to' => 86400])]],
        'mute without is_playing' => ['history' => [array_diff_key($row('mute'), ['is_playing' => true])]],
        'mute with false is_playing' => ['history' => [$row('mute', ['is_playing' => false])]],
        'zero volume' => ['history' => [$row('volume', ['volume' => 0])]],
        'string volume' => ['history' => [$row('volume', ['volume' => 'loud'])]],
        'report with details' => ['history' => [$row('report_problem', ['email' => 'a@example.com', 'uuid' => '00000000-0000-4000-8000-000000000001'])]],
        'report with a bad email' => ['history' => [$row('report_problem', ['email' => 'nope', 'uuid' => 'nope'])]],
        'error with details' => ['history' => [$row('error', ['error_details' => ['message' => 'm', 'params' => ['a' => 1], 'level' => 'warning']])]],
        'error with bad details' => ['history' => [$row('error', ['error_details' => ['message' => ['m'], 'params' => 'p']])]],
        'error without details' => ['history' => [$row('error')]],
        'old timestamp' => ['history' => [[...$base, 'timestamp' => 1_600_000_000]]],
        'zero video time' => ['history' => [[...$base, 'video_time' => 0, 'is_system_action' => false]]],
        'negative video time' => ['history' => [[...$base, 'video_time' => -1]]],
        'sparse keys' => ['history' => [3 => $row('play'), 7 => $row('seek'), 9 => $row('stop')]],
        'string keys' => ['history' => ['a' => $row('play'), 'b' => $row('volume')]],
        'dotted key' => ['history' => ['a.b' => $row('play'), 'c' => $row('pause')]],
        'valid and invalid actions' => ['history' => [$row('play'), [...$base, 'action' => 'rewind'], $row('seek'), [...$base, 'action' => null], $row('stop')]],
        '10 rows' => playerHistoryPayload(10),
        '250 rows' => playerHistoryPayload(250),
        '251 rows' => playerHistoryPayload(251),
        '251 rows with a bad action' => (static function (): array {
            $data = playerHistoryPayload(251);
            $data['history'][100]['action'] = 'rewind';

            return $data;
        })(),
    ];
}

it('gives the result of Laravel for the player history request', function (bool $requiredHistory): void {
    $class = $requiredHistory ? RequiredPlayerHistoryFormRequest::class : PlayerHistoryFormRequest::class;
    $outcomes = [];

    foreach (playerHistoryCases() as $name => $data) {
        $outcome = playerHistoryRequestOutcome($class, $data);

        expect($outcome)->toBe(playerHistoryNativeOutcome($class, $data), $name);
        $outcomes[$name] = isset($outcome['validated']) ? 'accepted' : 'rejected';
    }

    expect($outcomes['missing history'])->toBe($requiredHistory ? 'rejected' : 'accepted');
})->with([
    'optional history' => [false],
    'required history' => [true],
]);

final class EnumFallbackRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }
}

/**
 * Fails in strict mode, which it reads from the data of the validator.
 */
final class ModeAwarePlayerEnumRule extends Enum
{
    public function passes($attribute, $value): bool
    {
        return parent::passes($attribute, $value) && ($this->validator?->getData()['mode'] ?? null) !== 'strict';
    }
}

final class LenientPlayerEnumRule extends Enum
{
    public function passes($attribute, $value): bool
    {
        return true;
    }
}

/**
 * @return array<string, array{0: Closure(): array<int, mixed>, 1: bool}> rule list of the action field, and whether it gets a fast check
 */
function enumRuleVariants(): array
{
    return [
        'required string enum' => [fn (): array => ['required', 'string', new Enum(PlayerActionType::class)], true],
        'required enum' => [fn (): array => ['required', new Enum(PlayerActionType::class)], true],
        'only' => [fn (): array => ['required', 'string', Rule::enum(PlayerActionType::class)->only([PlayerActionType::Play, PlayerActionType::Pause])], true],
        'except' => [fn (): array => ['required', 'string', Rule::enum(PlayerActionType::class)->except(PlayerActionType::Stop)], true],
        'int enum' => [fn (): array => ['required', 'integer', new Enum(TestIntEnum::class)], true],
        'two enum rules' => [fn (): array => ['required', new Enum(PlayerActionType::class), Rule::enum(PlayerActionType::class)->except(PlayerActionType::Play)], true],
        'bail' => [fn (): array => ['bail', 'required', 'string', new Enum(PlayerActionType::class)], true],
        'nullable' => [fn (): array => ['nullable', 'string', new Enum(PlayerActionType::class)], false],
        'sometimes' => [fn (): array => ['sometimes', 'string', new Enum(PlayerActionType::class)], false],
        'subclass' => [fn (): array => ['required', 'string', new LenientPlayerEnumRule(PlayerActionType::class)], false],
        'subclass that reads the validator' => [fn (): array => ['required', 'string', new ModeAwarePlayerEnumRule(PlayerActionType::class)], false],
        'enum beside a rule object' => [fn (): array => ['required', 'string', new Enum(PlayerActionType::class), static function (string $attribute, mixed $value, Closure $fail): void {}], false],
    ];
}

it('fast-checks only a required rule list of strings and Laravel enum rules', function (Closure $rule, bool $fastChecked): void {
    expect(OptimizedValidator::buildFastChecks(['items.*.action' => $rule()]))->toHaveCount($fastChecked ? 1 : 0);
})->with(enumRuleVariants());

it('gives the result of Laravel for each enum rule variant', function (Closure $rule, bool $fastChecked, bool $fullPath): void {
    /** @var Closure(): array<int, mixed> $rule */
    $values = ['play', 'pause', 'stop', 'rewind', '', ' ', null, 1, 2, '2', 9, true, ['play'], PlayerActionType::Play, TestIntEnum::Low];
    $items = array_map(static fn (mixed $value): array => ['action' => $value, 'note' => 'n'], $values);
    $items[] = ['note' => 'without action'];

    foreach ([['items' => $items], ...array_map(static fn (array $item): array => ['items' => [$item, ['action' => 'play', 'note' => 'n']]], $items)] as $data) {
        // A rule that reads the validator fails in this mode.
        $data['mode'] = 'strict';
        // A probe reads the validator, so the request does not pass in RuleSet.
        $rules = static fn (): array => ['items' => 'array', 'items.*.action' => $rule(), 'items.*.note' => 'nullable|string', ...($fullPath ? ['mode' => [new RemainingRulesProbe()]] : [])];
        EnumFallbackRequest::$testRules = $rules();
        $request = EnumFallbackRequest::createFrom(Request::create('/test', 'POST'));
        $request->replace($data);
        $request->setContainer(app());
        $request->setRedirector(resolve(Redirector::class));

        if ($fullPath || array_filter($rule(), static fn (mixed $part): bool => $part instanceof Enum && $part::class !== Enum::class) !== []) {
            expect(playerHistoryValidator($request))->not->toBeInstanceOf(PrevalidatedValidator::class);
        }

        try {
            $request->validateResolved();
            $outcome = ['validated' => $request->validated()];
        } catch (ValidationException $validationException) {
            $outcome = ['errors' => $validationException->errors(), 'failed' => $validationException->validator->failed()];
        }

        $native = validator($data, $rules());
        $nativeOutcome = $native->fails() ? ['errors' => $native->errors()->toArray(), 'failed' => $native->failed()] : ['validated' => $native->validated()];

        expect($outcome)->toBe($nativeOutcome);
    }
})->with(enumRuleVariants())->with(['RuleSet first' => [false], 'full path' => [true]]);

it('fast-checks a required enum field at the top level', function (mixed $action, bool $fastChecked): void {
    $rules = ['action' => ['required', 'string', new Enum(PlayerActionType::class)], 'note' => 'nullable|string'];
    $data = ['note' => 'n', 'probe' => 'x'];

    if ($action !== 'missing') {
        $data['action'] = $action;
    }

    RemainingRulesProbe::$seen = [];
    EnumFallbackRequest::$testRules = [...$rules, 'probe' => ['required', new RemainingRulesProbe()]];
    $request = EnumFallbackRequest::createFrom(Request::create('/test', 'POST'));
    $request->replace($data);
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors(), 'failed' => $validationException->validator->failed()];
    }

    $native = validator($data, [...$rules, 'probe' => 'required']);
    $nativeOutcome = $native->fails() ? ['errors' => $native->errors()->toArray(), 'failed' => $native->failed()] : ['validated' => $native->validated()];

    expect($outcome)->toBe($nativeOutcome)
        ->and(playerActionAttributes(RemainingRulesProbe::$seen))->toBe($fastChecked ? [] : ['action']);
})->with([
    'valid' => ['play', true],
    'upper case' => ['PLAY', false],
    'unknown' => ['rewind', false],
    'blank' => ['  ', false],
    'null' => [null, false],
    'missing' => ['missing', false],
]);
