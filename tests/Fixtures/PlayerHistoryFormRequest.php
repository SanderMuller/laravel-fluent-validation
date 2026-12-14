<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\Rules\ArrayRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * A history of player actions with an enum action field. Most other fields
 * pair requiredIf with excludeUnless on that action. Laravel's enum rule is
 * validator-aware, so RuleSet does not validate the request first.
 */
class PlayerHistoryFormRequest extends FormRequest
{
    use HasFluentRules;

    public function schema(FluentSchema $rules): RuleSet
    {
        $action = 'history.*.action';

        return RuleSet::from([
            'history' => $this->history($rules)->max(250)->each([
                'action' => $rules->string()->required()->enum(PlayerActionType::class),
                'email' => $rules->email()->nullable()->requiredIf($action, 'report_problem')->excludeUnless($action, 'report_problem'),
                'is_playing' => $rules->boolean()->nullable()->requiredIf($action, 'mute', 'unmute', 'seek')->excludeUnless($action, 'mute', 'unmute', 'seek'),
                'is_system_action' => $rules->boolean()->nullable(),
                'seek_from' => $rules->numeric()->nullable()->requiredIf($action, 'seek')->excludeUnless($action, 'seek')->between(0, 86400),
                'seek_to' => $rules->numeric()->nullable()->requiredIf($action, 'seek')->excludeUnless($action, 'seek')->between(0, 86400),
                'timestamp' => $rules->numeric()->nullable()->min(1_700_000_000),
                'uuid' => $rules->uuid()->nullable()->requiredIf($action, 'report_problem')->excludeUnless($action, 'report_problem'),
                'video_time' => $rules->numeric()->nullable()->between(0, 86400),
                'volume' => $rules->numeric()->bail()->nullable()->requiredIf($action, 'volume')->excludeUnless($action, 'volume'),
                'error_details' => $rules->array()->bail()->nullable()->requiredIf($action, PlayerActionType::Error)->excludeUnless($action, PlayerActionType::Error)->children([
                    'message' => $rules->string()->bail()->nullable(),
                    'params' => $rules->array()->bail()->nullable(),
                    'level' => $rules->string()->bail()->nullable(),
                ]),
            ]),
        ]);
    }

    protected function history(FluentSchema $rules): ArrayRule
    {
        return $rules->array();
    }
}
