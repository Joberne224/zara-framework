<?php
declare(strict_types=1);

namespace Zara\Studio\Console;

use Symfony\Component\Console\Output\Output;

/** Keeps command output bounded before it is rendered in the Studio page. */
final class LimitedConsoleOutput extends Output
{
    private string $buffer = '';
    private bool $truncated = false;

    public function __construct(private readonly int $byteLimit)
    {
        parent::__construct(Output::VERBOSITY_NORMAL, false);
    }

    protected function doWrite(string $message, bool $newline): void
    {
        if ($this->truncated) {
            return;
        }

        $chunk = $message . ($newline ? PHP_EOL : '');
        $remaining = $this->byteLimit - strlen($this->buffer);
        if (strlen($chunk) > $remaining) {
            if ($remaining > 0) {
                $prefix = function_exists('mb_strcut')
                    ? mb_strcut($chunk, 0, $remaining, 'UTF-8')
                    : substr($chunk, 0, $remaining);
                while ($prefix !== '' && preg_match('//u', $prefix) !== 1) {
                    $prefix = substr($prefix, 0, -1);
                }
                $this->buffer .= $prefix;
            }
            $this->truncated = true;
            return;
        }

        $this->buffer .= $chunk;
    }

    public function content(): string
    {
        return $this->buffer . ($this->truncated ? PHP_EOL . '[Output truncated at the Studio limit.]' : '');
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }
}
