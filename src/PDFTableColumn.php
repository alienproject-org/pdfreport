<?php

namespace AlienProject\PDFReport;

/**
 * Column of a table (version 1.0.13)
 *
 * XML : <column field="amount" title="Amount" width="30" align="R" format="C2" aggregate="sum"/>
 *
 * File :       PDFTableColumn.php
 * @version  	1.0.13 - 02/12/2026
 */
class PDFTableColumn
{
    public const AGGREGATES = ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'];

    public string $field = '';                  // Data field name (lowercase)
    public string $value = '';                  // Value expression with placeholders (optional, eg. "{t1.first_name} {t1.last_name}"), replaces the field
    public string $title = '';                  // Header text
    public string $width = '*';                 // Width (user units, eg. mm) or "*" (the columns with "*" share the free space in equal parts)
    public string $align = 'L';                 // Horizontal alignment of the values : L, C, R, J
    public string $headerAlign = '';            // Horizontal alignment of the title (empty = same alignment of the values)
    public string $format = '';                 // Value format mask (eg. "C2", "F1", "I") or key of the format callback
    public string $aggregate = '';              // Aggregate function in the totals row : SUM, AVG, MIN, MAX, COUNT (empty = none)
    public string $totalFormat = '';            // Format mask of the total (empty = format of the column)
    public string $totalText = '';              // Fixed text in the totals row (used when the column has no aggregate function)
    public ?TextFit $textFit = null;            // null = truncate the text on a single line (default), otherwise the PdfBox text fit
    public ?PDFFontSettings $font = null;       // Font of the values (null = font of the table)
    public ?PDFFillSettings $fill = null;       // Background of the values (null = background of the row)
    public array $styles = [];                  // Conditional styles of the cells (PDFTableStyle)

    // Computed by PDFTable
    public float $x = 0.0;                      // Left position
    public float $computedWidth = 0.0;          // Width

    // Aggregate state
    private float $sum = 0.0;
    private int $numericCount = 0;
    private int $valueCount = 0;
    private ?float $min = null;
    private ?float $max = null;

    // true : the column takes a part of the free space of the table
    public function IsStar(): bool
    {
        $width = trim($this->width);
        return ($width === '' || $width === '*');
    }

    public function FixedWidth(): float
    {
        $width = trim($this->width);
        if (!is_numeric($width)) {
            throw new \Exception('PDFTableColumn : Invalid width [' . $this->width . '] of the column [' . $this->field . '], use a number or *');
        }
        return (float)$width;
    }

    public function ResetAggregate(): void
    {
        $this->sum = 0.0;
        $this->numericCount = 0;
        $this->valueCount = 0;
        $this->min = null;
        $this->max = null;
    }

    // Adds a value to the aggregate. COUNT counts the not empty values, SUM / AVG / MIN / MAX use only the numeric values
    public function AddValue($rawValue): void
    {
        if ($this->aggregate === '' || $rawValue === null || is_array($rawValue)) return;
        $text = trim((string)$rawValue);
        if ($text === '') return;
        $this->valueCount++;
        if (!is_numeric($text)) return;
        $value = (float)$text;
        $this->sum += $value;
        $this->numericCount++;
        $this->min = ($this->min === null) ? $value : min($this->min, $value);
        $this->max = ($this->max === null) ? $value : max($this->max, $value);
    }

    // Returns the aggregate value (null = no value, eg. average of an empty table)
    public function GetAggregate(): ?float
    {
        return match ($this->aggregate) {
            'SUM' => $this->sum,
            'AVG' => ($this->numericCount > 0) ? $this->sum / $this->numericCount : null,
            'MIN' => $this->min,
            'MAX' => $this->max,
            'COUNT' => (float)$this->valueCount,
            default => null,
        };
    }

    // Text of the column in the totals row
    public function GetTotalText(PDFReport $report, ?\Closure $replaceTags = null): string
    {
        if ($this->aggregate !== '') {
            $value = $this->GetAggregate();
            if ($value === null) return '';
            $format = $this->totalFormat;
            if ($format === '') {
                $format = ($this->aggregate === 'COUNT') ? 'I' : $this->format;
            }
            return $report->FormatChartValue($format, $value);
        }
        if ($this->totalText !== '') {
            return ($replaceTags !== null) ? (string)($replaceTags)($this->totalText) : $this->totalText;
        }
        return '';
    }
}
