<?php

namespace Leela\Ops\Support;

/**
 * For record services whose table has JSON columns: rows come back with those columns decoded to arrays
 * (MySQL returns JSON as text). The using class declares `protected array $jsonColumns`.
 */
trait DecodesJsonColumns
{
    protected function row(?object $row): ?array
    {
        $out = parent::row($row);
        if ($out === null) {
            return null;
        }
        foreach ($this->jsonColumns as $column) {
            if (isset($out[$column]) && is_string($out[$column])) {
                $out[$column] = json_decode($out[$column], true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $out;
    }

    /** @return string JSON text for a column value (arrays only). */
    protected function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
