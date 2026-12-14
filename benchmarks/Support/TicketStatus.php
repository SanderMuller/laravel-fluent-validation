<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks\Support;

enum TicketStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Closed = 'closed';
}
