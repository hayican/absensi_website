<?php

namespace App\Services;

class CsvSanitizer
{
    public function sanitizeCell(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $hasLeadingControl = $value !== '' && in_array($value[0], ["\t", "\r", "\n", '|'], true);

        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (! $hasLeadingControl && $this->isPlainNumber($trimmed)) {
            return $trimmed;
        }

        if ($hasLeadingControl || in_array($trimmed[0], ['=', '+', '-', '@', '|'], true)) {
            return "'".$trimmed;
        }

        return $trimmed;
    }

    public function hasFormulaPrefix(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (in_array($value[0], ["\t", "\r", "\n", '|'], true)) {
            return true;
        }

        $trimmed = ltrim($value);
        if ($trimmed === '' || $this->isPlainNumber($trimmed)) {
            return false;
        }

        return in_array($trimmed[0], ['=', '+', '-', '@', '|'], true);
    }

    private function isPlainNumber(string $value): bool
    {
        return $value === '-' || preg_match('/^-?\d+(?:\.\d+)?(?:,-?\d+(?:\.\d+)?)?$/', $value) === 1;
    }
}
