<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Cache\ArrayStore;
use Throwable;

final class ThrowingCacheStore extends ArrayStore
{
    public function __construct(
        private readonly Throwable $failure,
        private readonly bool $failOnRead = false,
        private readonly bool $failOnWrite = false,
    ) {
        parent::__construct();
    }

    public function get($key)
    {
        $this->failIf($this->failOnRead);

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        $this->failIf($this->failOnWrite);

        return parent::put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $this->failIf($this->failOnWrite);

        return parent::increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        $this->failIf($this->failOnWrite);

        return parent::decrement($key, $value);
    }

    public function forever($key, $value)
    {
        $this->failIf($this->failOnWrite);

        return parent::forever($key, $value);
    }

    public function touch($key, $seconds)
    {
        $this->failIf($this->failOnWrite);

        return parent::touch($key, $seconds);
    }

    private function failIf(bool $shouldFail): void
    {
        if ($shouldFail) {
            throw $this->failure;
        }
    }
}
