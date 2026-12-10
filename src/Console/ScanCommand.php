<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Console;

use Illuminate\Console\Command;
use Nuvion\Laravel\Payments;

final class ScanCommand extends Command
{
    protected $signature = 'nuvion:scan';

    protected $description = 'Confirm unfinished open banking payments, match bank deposits and expire unpaid transfers';

    public function handle(Payments $payments): int
    {
        $payments->scan();

        return self::SUCCESS;
    }
}
