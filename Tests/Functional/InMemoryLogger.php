<?php

declare(strict_types=1);

namespace Xima\XimaOauth2Extended\Tests\Functional;

use Psr\Log\AbstractLogger;

final class InMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string)$message];
    }

    public function messages(): string
    {
        return implode("\n", array_column($this->records, 'message'));
    }
}
