<?php

declare(strict_types=1);

namespace Zara\Config\Editor;

/**
 * Whole-file validation: duplicate keys, malformed lines, and keys that
 * changed type expectations relative to the framework schema.
 */
final class EnvValidator
{
    public function __construct(private readonly EnvSchema $schema)
    {
    }

    /**
     * @param list<array{key: string, value: string, commented: bool}> $entries
     * @return list<string> English error messages, empty when the file is clean
     */
    public function validateFile(array $entries): array
    {
        $errors = [];
        $seen = [];
        foreach ($entries as $entry) {
            if ($entry['commented']) {
                continue;
            }
            if (isset($seen[$entry['key']])) {
                $errors[] = sprintf('Duplicate key "%s": the file defines it more than once.', $entry['key']);
                continue;
            }
            $seen[$entry['key']] = true;

            $error = $this->schema->validate($entry['key'], $entry['value']);
            if ($error !== null) {
                $errors[] = sprintf('Key "%s": %s', $entry['key'], $error);
            }
        }

        return $errors;
    }
}
