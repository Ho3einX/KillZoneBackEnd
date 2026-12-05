<?php

declare(strict_types=1);

namespace App\Modules\Wallet;

use App\Core\ApiException;

final class InsufficientFundsException extends ApiException
{
    public function __construct(string $key = 'rooms.insufficient_balance')
    {
        parent::__construct($key, 422, [], [], 'insufficient_balance');
    }
}
