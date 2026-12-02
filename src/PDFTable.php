<?php

namespace AlienProject\PDFReport;

/**
 * Table class (version 1.0.13)
 *
 * Prints a table with a header row (titles), the data rows (fixed height, values that do not fit are truncated) and an
 * optional totals row (aggregate functions SUM, AVG, MIN, MAX, COUNT). When the rows do not fit in the page (y_end or
 * rows_count reached) the table continues on a new page: the page_footer content is printed on the page left, the
 * page_header content on the new page, then the header row is printed again (repeat_header) and the rows continue from y_start_next.
 *
 * The table is built by PDFReport.ProcessTable() (XML element <table>), that sets the callbacks used to evaluate the
 * conditions, to replace the placeholders and to add the new pages.
 *
 * File :       PDFTable.php
 * @version  	1.0.13 - 02/12/2026
 */
class PDFTable
{
    public const EPSILON = 0.001;                   // Tolerance of the position comparisons (user units)

    // Position and size
    public float $x = 0.0;                          // Left position
    public float $width = 0.0;                      // Table width (0 = sum of the fixed column widths)
    public float $yStart = 0.0;                     // Y of the first row on the first page
    public float $yStartNext = 0.0;                 // Y of the first row on the next pages
    public float $yEnd = 287.0;                     // The rows are printed above this Y, then the table continues on a new page
    public int $rowsCount = 0;                      // Max data rows per page (0 = no limit, only y_end)
    public float $rowHeight = 6.0;                  // Height of the data rows
    public float $headerHeight = 6.0;               // Height of the header row
    public float $totalHeight = 6.0;                // Height of the totals row
    public string $vertAlign = 'M';                 // Vertical alignment of the text in the cells : T, M, B

    // Header, totals and empty table
    public bool $showHeader = true;
    public bool $repeatHeader = true;               // Header row printed again on each new page
    public bool $showTotals = false;
    public string $totalLabel = '';                 // Label of the totals row, printed in the columns before the first column with a total
    public string $totalAlign = 'L';
    public string $emptyText = '';                  // Text printed when the table has no rows (empty = only the header)
    public string $ellipsis = '...';                // Appended to a truncated value (empty = no ellipsis)

    // Borders : O = outer, H = horizontal inner lines, V = vertical inner lines, S = lines below the header and above the totals,
    // A (or 1) = all (OHV), N (or 0) = none
    public string $border = 'A';
    public ?PDFLineSettings $outerLine = null;      // null = default line
    public ?PDFLineSettings $innerLine = null;

    // Fonts and backgrounds
    public PDFFontSettings $font;
    public PDFFontSettings $headerFont;
    public PDFFontSettings $totalFont;
    public ?PDFFillSettings $fill = null;           // Background of the data rows (null = no background)
    public ?PDFFillSettings $altFill = null;        // Background of the even data rows (alternate rows)
    public ?PDFFillSettings $headerFill = null;
    public ?PDFFillSettings $totalFill = null;

    // Columns, conditional row styles and data
    public array $columns = [];                     // PDFTableColumn
    public array $rowStyles = [];                   // PDFTableStyle
    public array $rows = [];                        // Data rows (associative arrays)

    // Callbacks set by PDFReport
    public ?\Closure $onRow = null;                 // function(?array $row, int $rowNumber): void   Current row (placeholders {id.field})
    public ?\Closure $evaluate = null;              // function(string $condition): bool             Evaluates a condition
    public ?\Closure $replaceTags = null;           // function(string $text): string                Replaces the placeholders
    public ?\Closure $onPageBreak = null;           // function(): void                              page_footer, new page, page_header

    // Results
    public float $yPrinted = 0.0;                   // Y below the last printed row (totals included)
    public int $pageBreaks = 0;                     // Number of pages added by the table

    private ?PDFReport $report = null;
    private float $segmentTop = 0.0;                // Top of the part of the table printed on the current page
    private array $hLines = [];                     // Bottom of each row printed on the current page : [y, type]
    private array $vLines = [];                     // Vertical inner lines : column index => [[top, bottom], ...]

    /**
     * @param string $id                    Table id (lowercase), used in the placeholders {id.field}
     * @param PDFFontSettings $font         Font of the data rows
     */
    public function __construct(public string $id, PDFFontSettings $font)
    {
        $this->font = clone $font;
        $this->headerFont = clone $font;
        $this->headerFont->style = 'B';
        $this->totalFont = clone $this->headerFont;
    }

    // ***************************

    /**
     * Computes the position and the width of the columns. The columns with width "*" share in equal parts the space
     * left by the fixed width columns (the table width is required)
     */
    public function PrepareColumns(): void
    {
        if (count($this->columns) == 0) {
            throw new \Exception('PDFTable(' . $this->id . ') : No columns defined, add a <columns> element with at least one <column>');
        }
        $fixedWidth = 0.0;
        $starCount = 0;
        foreach ($this->columns as $column) {
            if ($column->IsStar()) $starCount++;
            else $fixedWidth += $column->FixedWidth();
        }
        $tableWidth = $this->width;
        if ($tableWidth <= 0) {
            if ($starCount > 0) {
                throw new \Exception('PDFTable(' . $this->id . ') : The table width (width or x2) is required when a column has width="*"');
            }
            $tableWidth = $fixedWidth;
        }
        $starWidth = 0.0;
        if ($starCount > 0) {
            $starWidth = ($tableWidth - $fixedWidth) / $starCount;
            if ($starWidth <= self::EPSILON) {
                throw new \Exception('PDFTable(' . $this->id . ') : No space left for the columns with width="*" (table width ' . $tableWidth . ', fixed columns ' . $fixedWidth . ')');
            }
        }
        $x = $this->x;
        foreach ($this->columns as $column) {
            $column->x = $x;
            $column->computedWidth = $column->IsStar() ? $starWidth : $column->FixedWidth();
            $x += $column->computedWidth;
        }
        $this->width = $x - $this->x;
    }

    // ***************************

    /**
     * Prints the table
     */
    public function Render(PDFReport $report): void
    {
        $this->report = $report;
        $this->PrepareColumns();
        if ($this->rowHeight <= 0) {
            throw new \Exception('PDFTable(' . $this->id . ') : row_height must be greater than 0');
        }
        // A new page must hold at least the header and one row (or the totals row), otherwise the table would add pages forever
        $minHeight = (($this->showHeader && $this->repeatHeader) ? $this->headerHeight : 0.0) + max($this->rowHeight, $this->showTotals ? $this->totalHeight : 0.0);
        if ($this->yStartNext + $minHeight > $this->yEnd + self::EPSILON) {
            throw new \Exception('PDFTable(' . $this->id . ') : No space for the rows on the next pages, y_end (' . $this->yEnd . ') must be greater than y_start_next (' . $this->yStartNext . ') + header and row height');
        }
        foreach ($this->columns as $column) {
            $column->ResetAggregate();
        }
        $this->hLines = [];
        $this->vLines = [];
        $this->pageBreaks = 0;

        $y = $this->yStart;
        // The header and the first row must fit in the first page, otherwise the table starts on a new page
        $firstHeight = ($this->showHeader ? $this->headerHeight : 0.0) + $this->rowHeight;
        if ($y + $firstHeight > $this->yEnd + self::EPSILON) {
            $this->PageBreak();
            $y = $this->yStartNext;
        }
        $this->segmentTop = $y;
        if ($this->showHeader) {
            $y = $this->DrawHeader($y);
        }

        // Data rows
        if (count($this->rows) == 0 && $this->emptyText !== '') {
            $y = $this->DrawSpanRow($y, $this->emptyText);
        }
        $pageRows = 0;
        foreach (array_values($this->rows) as $index => $row) {
            if ($y + $this->rowHeight > $this->yEnd + self::EPSILON || ($this->rowsCount > 0 && $pageRows >= $this->rowsCount)) {
                $y = $this->NewPage($y);
                $pageRows = 0;
            }
            $this->SetCurrentRow($row, $index + 1);
            $y = $this->DrawRow($y, $row, $index);
            $pageRows++;
        }
        $this->SetCurrentRow(null, 0);

        // Totals row
        if ($this->showTotals) {
            if ($y + $this->totalHeight > $this->yEnd + self::EPSILON) {
                $y = $this->NewPage($y);
            }
            $y = $this->DrawTotals($y);
        }
        $this->CloseSegment($y);
        $this->yPrinted = $y;
        $report->PdfSetDefaultFont();
    }

    // ***************************

    // Ends the current page (borders), adds a new page and prints the header row again. Returns the Y of the next row
    private function NewPage(float $y): float
    {
        $this->CloseSegment($y);
        $this->PageBreak();
        $y = $this->yStartNext;
        $this->segmentTop = $y;
        if ($this->showHeader && $this->repeatHeader) {
            $y = $this->DrawHeader($y);
        }
        return $y;
    }

    private function PageBreak(): void
    {
        $this->pageBreaks++;
        if ($this->onPageBreak !== null) {
            ($this->onPageBreak)();
        }
    }

    private function SetCurrentRow(?array $row, int $rowNumber): void
    {
        if ($this->onRow !== null) {
            ($this->onRow)($row, $rowNumber);
        }
    }

    // ***************************

    private function DrawHeader(float $y): float
    {
        $this->FillRow($y, $this->headerHeight, $this->headerFill);
        foreach ($this->columns as $column) {
            $align = ($column->headerAlign !== '') ? $column->headerAlign : $column->align;
            $this->DrawCell($column->x, $y, $column->computedWidth, $this->headerHeight, $column->title, $this->headerFont, null, $align, null);
        }
        $this->AddRowLines($y, $y + $this->headerHeight, 0, 'header');
        return $y + $this->headerHeight;
    }

    // ***************************

    private function DrawRow(float $y, array $row, int $index): float
    {
        $fields = array_change_key_case($row, CASE_LOWER);
        // Row background : alternate rows, then the conditional row styles
        $rowFill = ($this->altFill !== null && $index % 2 == 1) ? $this->altFill : $this->fill;
        $rowStyle = $this->MatchStyles($this->rowStyles);
        $rowStyleFill = ($rowStyle !== null) ? $rowStyle->GetFill() : null;
        $this->FillRow($y, $this->rowHeight, $rowStyleFill ?? $rowFill);

        foreach ($this->columns as $column) {
            // Value : field of the row, or expression with placeholders
            if ($column->value !== '') {
                $rawValue = $this->ReplaceTags($column->value);
            } else {
                $rawValue = $fields[$column->field] ?? '';
            }
            if ($rawValue === null || is_array($rawValue)) $rawValue = '';
            $column->AddValue($rawValue);
            $text = (string)$rawValue;
            if ($column->format !== '' && $text !== '') {
                $text = $this->report->FormatValue($column->format, $rawValue);
            }

            // Style : column, then conditional row style, then conditional cell style. The background of the row is
            // already drawn: a cell is filled only when its background is different (column or cell style)
            $font = $column->font ?? $this->font;
            $fill = ($rowStyleFill === null) ? $column->fill : null;
            if ($rowStyle !== null) {
                $font = $rowStyle->ApplyToFont($font);
            }
            $cellStyle = $this->MatchStyles($column->styles);
            if ($cellStyle !== null) {
                $font = $cellStyle->ApplyToFont($font);
                $fill = $cellStyle->GetFill() ?? $fill;
            }
            $this->DrawCell($column->x, $y, $column->computedWidth, $this->rowHeight, $text, $font, $fill, $column->align, $column->textFit);
        }
        $this->AddRowLines($y, $y + $this->rowHeight, 0, 'row');
        return $y + $this->rowHeight;
    }

    // ***************************

    // A single cell as wide as the table (eg. the text of an empty table)
    private function DrawSpanRow(float $y, string $text): float
    {
        $this->DrawCell($this->x, $y, $this->width, $this->rowHeight, $text, $this->font, $this->fill, 'C', null);
        $this->AddRowLines($y, $y + $this->rowHeight, count($this->columns), 'row');
        return $y + $this->rowHeight;
    }

    // ***************************

    private function DrawTotals(float $y): float
    {
        $columnCount = count($this->columns);
        $this->FillRow($y, $this->totalHeight, $this->totalFill);
        // The label fills the columns before the first column with a total (or a total text)
        $spanEnd = 0;
        if ($this->totalLabel !== '') {
            while ($spanEnd < $columnCount && $this->columns[$spanEnd]->aggregate === '' && $this->columns[$spanEnd]->totalText === '') {
                $spanEnd++;
            }
            if ($spanEnd > 0) {
                $lastColumn = $this->columns[$spanEnd - 1];
                $spanWidth = $lastColumn->x + $lastColumn->computedWidth - $this->columns[0]->x;
                $this->DrawCell($this->columns[0]->x, $y, $spanWidth, $this->totalHeight, $this->totalLabel, $this->totalFont, null, $this->totalAlign, null);
            }
        }
        for ($i = $spanEnd; $i < $columnCount; $i++) {
            $column = $this->columns[$i];
            $text = $column->GetTotalText($this->report, $this->replaceTags);
            $this->DrawCell($column->x, $y, $column->computedWidth, $this->totalHeight, $text, $this->totalFont, null, $column->align, null);
        }
        $this->AddRowLines($y, $y + $this->totalHeight, $spanEnd, 'total');
        return $y + $this->totalHeight;
    }

    // ***************************

    /**
     * Background of a whole row (header, data or totals row), drawn as a single rectangle: the adjacent cells of the same
     * color would show thin light seams in the PDF viewers (anti-aliasing of the cell edges)
     */
    private function FillRow(float $y, float $height, ?PDFFillSettings $fill): void
    {
        if ($fill === null) return;
        $this->report->PdfBox($this->x, $y, $this->x + $this->width, $y + $height, '', $this->font, 'L', 'M', 0, null, $fill, 0.0, TextFit::None);
    }

    // ***************************

    /**
     * Prints a cell. With textFit null the text is truncated on a single line (with the ellipsis), otherwise the PdfBox text fit is used
     */
    private function DrawCell(float $x, float $y, float $width, float $height, string $text, PDFFontSettings $font, ?PDFFillSettings $fill, string $align, ?TextFit $textFit): void
    {
        if ($textFit === null) {
            $this->report->PdfSetFont($font);               // Font used to measure the text
            $text = $this->FitText($text, $width);
            $textFit = TextFit::None;
        }
        $this->report->PdfBox($x, $y, $x + $width, $y + $height, $text, $font, $align, $this->vertAlign, 0, null, $fill, 0.0, $textFit);
    }

    // ***************************

    // Truncates the text so that it fits on a single line of the cell (with the current font)
    private function FitText(string $text, float $width): string
    {
        $text = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $text);
        if ($text === '') return $text;
        $pdf = $this->report->pdf;
        $paddings = $pdf->getCellPaddings();
        $available = $width - $paddings['L'] - $paddings['R'] - 0.01;
        if ($pdf->GetStringWidth($text) <= $available) return $text;

        $ellipsis = $this->ellipsis;
        $ellipsisWidth = ($ellipsis !== '') ? $pdf->GetStringWidth($ellipsis) : 0.0;
        if ($ellipsisWidth > $available) {
            $ellipsis = '';
            $ellipsisWidth = 0.0;
        }
        // Binary search of the longest beginning of the text that fits
        $low = 0;
        $high = mb_strlen($text) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($pdf->GetStringWidth(mb_substr($text, 0, $mid)) + $ellipsisWidth <= $available) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }
        return rtrim(mb_substr($text, 0, $low)) . $ellipsis;
    }

    // ***************************

    // Returns the merge of the styles whose condition is true (null = no style)
    private function MatchStyles(array $styles): ?PDFTableStyle
    {
        $result = null;
        foreach ($styles as $style) {
            if ($style->when === '' || ($this->evaluate !== null && ($this->evaluate)($style->when))) {
                if ($result === null) $result = new PDFTableStyle();
                $result->Merge($style);
            }
        }
        return $result;
    }

    private function ReplaceTags(string $text): string
    {
        return ($this->replaceTags !== null) ? (string)($this->replaceTags)($text) : $text;
    }

    // ***************************

    /**
     * Records the borders of a printed row. $spanEnd : the vertical lines between the first $spanEnd columns are not
     * printed (cell that fills more columns). $type : header, row, total
     */
    private function AddRowLines(float $top, float $bottom, int $spanEnd, string $type): void
    {
        $this->hLines[] = [ $top, $bottom, $type ];
        for ($i = 1; $i < count($this->columns); $i++) {
            if ($i < $spanEnd) continue;
            $segments = $this->vLines[$i] ?? [];
            $last = count($segments) - 1;
            if ($last >= 0 && abs($segments[$last][1] - $top) < self::EPSILON) {
                $segments[$last][1] = $bottom;          // Continues the previous line
            } else {
                $segments[] = [ $top, $bottom ];
            }
            $this->vLines[$i] = $segments;
        }
    }

    // ***************************

    // Prints the borders of the part of the table printed on the current page
    private function CloseSegment(float $bottom): void
    {
        $top = $this->segmentTop;
        $hLines = $this->hLines;
        $vLines = $this->vLines;
        $this->hLines = [];
        $this->vLines = [];
        if ($bottom - $top <= self::EPSILON) return;

        $code = strtoupper(trim($this->border));
        if ($code === 'A' || $code === '1') $code = 'OHV';
        if ($code === 'N' || $code === '0') $code = '';
        $outer = str_contains($code, 'O');
        $horizontal = str_contains($code, 'H');
        $vertical = str_contains($code, 'V');
        $separators = str_contains($code, 'S');
        $innerLine = $this->innerLine ?? $this->report->GetDefaultLine();
        $outerLine = $this->outerLine ?? $this->report->GetDefaultLine();
        $x1 = $this->x;
        $x2 = $this->x + $this->width;

        // Horizontal inner lines (the bottom of the last row is the outer border)
        $count = count($hLines);
        for ($i = 0; $i < $count - 1; $i++) {
            [ , $lineY, $type ] = $hLines[$i];
            $nextType = $hLines[$i + 1][2];
            $isSeparator = ($type === 'header' || $nextType === 'total');
            if ($horizontal || ($separators && $isSeparator)) {
                $this->report->PdfLine($x1, $lineY, $x2, $lineY, $innerLine);
            }
        }
        // Vertical inner lines
        if ($vertical) {
            foreach ($vLines as $i => $segments) {
                $lineX = $this->columns[$i]->x;
                foreach ($segments as [ $lineTop, $lineBottom ]) {
                    $this->report->PdfLine($lineX, $lineTop, $lineX, $lineBottom, $innerLine);
                }
            }
        }
        // Outer border
        if ($outer) {
            $this->report->PdfLine($x1, $top, $x2, $top, $outerLine);
            $this->report->PdfLine($x1, $bottom, $x2, $bottom, $outerLine);
            $this->report->PdfLine($x1, $top, $x1, $bottom, $outerLine);
            $this->report->PdfLine($x2, $top, $x2, $bottom, $outerLine);
        }
    }
}
