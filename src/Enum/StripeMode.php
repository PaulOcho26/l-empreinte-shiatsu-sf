<?php

namespace App\Enum;

enum StripeMode: string
{
    case TEST = 'test';
    case LIVE = 'live';

    public function isLive(): bool
    {
        return $this === self::LIVE;
    }

    public function matchesSessionId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Acs_'.$this->value.'_[A-Za-z0-9]+\z/', $id) === 1;
    }
}
