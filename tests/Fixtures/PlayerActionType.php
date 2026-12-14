<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

enum PlayerActionType: string
{
    case CancelFullscreen = 'cancel_fullscreen';
    case Completed = 'completed';
    case EndReached = 'end_reached';
    case Error = 'error';
    case Fullscreen = 'fullscreen';
    case Loop = 'loop';
    case Mute = 'mute';
    case Pause = 'pause';
    case Play = 'play';
    case ReportProblem = 'report_problem';
    case Seek = 'seek';
    case Stop = 'stop';
    case PerformanceIssue = 'time_update_performance_issue';
    case Unmute = 'unmute';
    case Volume = 'volume';
}
