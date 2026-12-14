<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks\Support;

enum TicketPriority: int
{
    case Low = 1;
    case Normal = 2;
    case High = 3;
    case Urgent = 4;
}
