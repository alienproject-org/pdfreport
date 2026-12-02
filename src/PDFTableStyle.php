<?php

namespace AlienProject\PDFReport;

/**
 * Conditional style of a table row or cell (version 1.0.13)
 *
 * XML : <rowstyle when="{t1.status}=KO" fill="FDECEA"/>  (table level, applied to the whole row)
 *       <style when="{t1.qty}&lt;0" color="CC0000" fontstyle="B"/>  (column level, applied to the cell)
 * An empty condition is always true. When more styles match, they are applied in order (the last one wins).
 *
 * File :       PDFTableStyle.php
 * @version  	1.0.13 - 02/12/2026
 */
class PDFTableStyle
{
    /**
     * @param string $when          Condition (same syntax of printif), empty = always applied
     * @param string $color         Font color (RGB hex, eg. CC0000), empty = not changed
     * @param string $fill          Background color (RGB hex, eg. FDECEA), empty = not changed
     * @param string|null $fontStyle Font style (B, I, U, BI, ...), null = not changed
     * @param float $fontSize       Font size (points), 0 = not changed
     */
    public function __construct(public string $when = '',
                                public string $color = '',
                                public string $fill = '',
                                public ?string $fontStyle = null,
                                public float $fontSize = 0.0)
    {
        $this->color = ltrim(trim($this->color), '#');
        $this->fill = ltrim(trim($this->fill), '#');
    }

    // Copies into this style the settings set in another style
    public function Merge(PDFTableStyle $style): void
    {
        if ($style->color !== '') $this->color = $style->color;
        if ($style->fill !== '') $this->fill = $style->fill;
        if ($style->fontStyle !== null) $this->fontStyle = $style->fontStyle;
        if ($style->fontSize > 0) $this->fontSize = $style->fontSize;
    }

    // Returns a copy of the font with the settings of this style
    public function ApplyToFont(PDFFontSettings $font): PDFFontSettings
    {
        $newFont = clone $font;
        if ($this->color !== '') $newFont->SetRGBColor($this->color);
        if ($this->fontStyle !== null) $newFont->style = $this->fontStyle;
        if ($this->fontSize > 0) $newFont->size = $this->fontSize;
        return $newFont;
    }

    // Background fill of this style, null = not changed
    public function GetFill(): ?PDFFillSettings
    {
        return ($this->fill !== '') ? new PDFFillSettings('S', $this->fill) : null;
    }
}
