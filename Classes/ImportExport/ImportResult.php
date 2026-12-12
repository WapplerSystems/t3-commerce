<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ImportExport;

/** Outcome of a product import: counters and the problems per CSV line (line 1 = header). */
final class ImportResult
{
    public int $created = 0;
    public int $updated = 0;
    public int $deleted = 0;
    public int $storeRows = 0;
    public int $languageRows = 0;
    /** @var array<int, list<string>> line => messages */
    public array $errors = [];

    public function __construct(public readonly bool $dryRun) {}

    public function error(int $line, string $message): void
    {
        $this->errors[$line][] = $message;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** @return list<string> */
    public function messages(): array
    {
        $out = [];
        ksort($this->errors);
        foreach ($this->errors as $line => $messages) {
            foreach ($messages as $message) {
                $out[] = ($line > 0 ? 'line ' . $line . ': ' : '') . $message;
            }
        }
        return $out;
    }
}
