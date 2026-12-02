<?php

namespace AlienProject\PDFReport;

/*
 * Requirements:
 * - PHP Version 8.2 or greater
 * - TCPDF php library
 * 
 * https://tcpdf.org/docs/srcdoc/TCPDF/classes-TCPDF/       TCPDF ver.6.10.0 online help 
 *
 */

/**
 * PDFReport class
 *
 * PDF report generation based on XML template
 * 
 * File :       PDFReport.php
 * @package  	PDFReport - Library for generating PDF documents based on XML template
 * @version  	1.0.13 - 02/12/2026
 * @category    PHP Class Library
 * @copyright 	2026 - Alien Project
 * @license 	https://alienproject.org/index/gnu_lgpl
 * @author   	MaxBR8 <contact@alienproject.org>
 * @access   	public
 * 
 * @see      	https://tcpdf.org/docs/srcdoc/TCPDF/classes-TCPDF/
 * @see         https://github.com/tecnickcom/TCPDF/blob/main/examples/example_027.php
 */
class PDFReport
{
    public const CHART_TITLE_MARGIN = 1.5;              // Space (mm) between the built-in title of a chart and the chart area
	public string $version = '1.0.13 - 02/12/2026';
    public string $xmlTemplateFileName = '';            // Transformations : XML template file name -> XML template string -> Template array
    public string $xmlTemplate = '';                    // XML template string
    private $template = null;                           // Template (array format) extracted from the XML template string
    private $varList = [];                              // Associative array : Variable Key (UPPERCASE) -> Variable Value  (add variables here using the SetVar command)
    public ?\TCPDF $pdf = null;                         // The TCPDF library is in the global namespace
    private $pageIndex = 0;
    private $pageCount = 0;
    private $sections = [];
    private $contents = [];
    private $prevSec = null;
    private string $currentSectionId = '';              // Current section id (build in progress)
    // PDF current settings
    private ?PDFPageSettings $page = null;              // PDF current page settings
    private ?PDFFontSettings $font = null;              // PDF current font settings
    private ?PDFLineSettings $line = null;              // PDF current line settings
    private ?PDFBarcodeSettings $barcode = null;
    private ?PDFFillSettings $fill = null;              // PDF current fill settings
    private float $opacity = 1.0;                       // Current opacity/transparent (alpha color component setting, range: 0.0 .. 1.0)
    private TextFit $textFit = TextFit::Auto;           // PDF current (default) text fit into box area
    // Other settings
    private $datalist = [];                             // Datalist (the placeholders used for the graphs will be replaced with the data from the datalist)
    // Custom callback
    private $formatCallback = null;
    // Output
    private string $outputData = '';                    // Document returned by the output element when dest is "S" (PDF as string) or "E" (base64 email attachment)
    private ?int $totalPages = null;                    // Total number of pages ({PAGECOUNT}), known after the first build pass
    private bool $countingPass = false;                 // true : first build pass, only to count the pages (no output)
    // Tables (version 1.0.13)
    private array $tableData = [];                      // Data rows of the tables set by SetTableData : table id => rows
    private array $tables = [];                         // Printed tables : table id => end position and page break settings (used by print_content after="id")
    private ?array $tableRow = null;                    // Current row of the table being printed : ['id' => table id, 'row' => row] (placeholders {id.field})
    private bool $tableRendering = false;               // true : a table is being printed


    // ***************************

    /**
     * Class constructor. Initializes the main properties of the class.
     * 
     * @access public
     * @param string $xmlTemplateFileName	Optional. Template XML file name,
     * @return void                         No return
     */
    function __construct(string $xmlTemplateFileName = '')
    {
        $this->page = new PDFPageSettings();
        $this->font = new PDFFontSettings();
        $this->line = new PDFLineSettings();
        $this->barcode = new PDFBarcodeSettings();
        $this->fill = new PDFFillSettings();
        $this->InitializeSystemVar();
        if (strlen($xmlTemplateFileName) > 0)
            $this->LoadTemplate($xmlTemplateFileName);        
    }

    // ***************************

    /**
     * Set the callback function for formatting values
     * 
     * @param callable $callback Function that takes ($fieldName, $fieldValue) and returns the value of $fieldValue formatted (string) with custom logic
     */
    public function SetFormatCallback(callable $callback): void
    {
        $this->formatCallback = $callback;
    }

    // ***************************

    /**
     * Formats a value using the callback if defined, otherwise format using fieldKey as a format string (eg. "C3 $" > currency, 3 decimals, " $" symbol).
     * Returns the value as is if fieldKey is a format not supported.
     * 
     * @param string $fieldKey  Reference key used in the callback function to select the formatting algorithm. Mask: "FXS" F:format ("F":float, "I":integer, "P":%, "C":currency, "N":none), X:0..9 (decimal count), S:symbol (" $", " €", "")
     * @param mixed $fieldValue Value to format
     * @return string Formatted value
     */
    public function FormatValue(string $fieldKey, $fieldValue): string
    {
        // Apply custom format code (if defined) using $fieldKey as a reference key
        if ($this->formatCallback !== null && is_callable($this->formatCallback)) {
            $sRet = call_user_func($this->formatCallback, $fieldKey, $fieldValue);
            if (!empty($sRet)) return $sRet;
        }
        // Apply standard format using $fieldKey as a format mask
        $formatted = (string)$fieldValue;
        $firstChar = strtoupper($fieldKey[0] ?? '');
        $decCount = $fieldKey[1] ?? '';
        $symbol = null;
        if (strlen($fieldKey) > 2) {
            $symbol = substr($fieldKey, 2);
        }

        $currencySymbol = (string)$this->GetVar('CURRENCYSYMBOL', ' €');
        $numericSymbol = (string)$this->GetVar('NUMERICSYMBOL', '');
        $currencyDecimalCount = (int)$this->GetVar('CURRENCYDECIMALCOUNT', 2);
        $numericDecimalCount = (int)$this->GetVar('NUMERICDECIMALCOUNT', 2);
        $numericDecimalSeparator = (string)$this->GetVar('NUMERICDECIMALSEPARATOR', ',');
        $numericThousandSeparator = (string)$this->GetVar('NUMERICTHOUSANDSEPARATOR', '.');

        switch ($firstChar) {
            case 'F':
                // Float with decimals
                if (!ctype_digit($decCount)) {
                    $decCount =  $numericDecimalCount;
                }
                $formatted = number_format((float)$fieldValue, $decCount, $numericDecimalSeparator, $numericThousandSeparator);
                $formatted .= $numericSymbol;
                break;
            case 'I':
                // Integer without decimals
                $formatted = number_format((float)$fieldValue, 0, $numericDecimalSeparator, $numericThousandSeparator);
                $formatted .= $numericSymbol;
                break;
            case 'P':
            case '%':
                // Percentage (%)
                if (is_null($symbol)) {
                    $symbol = ' %';
                }
                if (!ctype_digit($decCount)) {
                    $decCount = $numericDecimalCount;
                }
                $formatted = number_format((float)$fieldValue, $decCount, $numericDecimalSeparator, $numericThousandSeparator);
                $formatted .= $symbol;
                break;
            case 'C':
                // Currency
                if (is_null($symbol)) {
                    $symbol = $currencySymbol;
                }
                if (!ctype_digit($decCount)) {
                    $decCount = $currencyDecimalCount;
                }
                $formatted = number_format((float)$fieldValue, $decCount, $numericDecimalSeparator, $numericThousandSeparator);
                $formatted .= $symbol;
                break;
            case 'N':
                // None (empty value)
                $formatted = '';
                break;
        }
        return $formatted;
    }

    // ***************************

    /**
     * Formats a numeric value printed by a chart (axis labels, legend values, gauge min / max): with the format mask, if set 
     * (eg. "F1", "I", "C0 $", "P0", or a key of the format callback), otherwise with the separators of the number format variables 
     * (NUMERICDECIMALSEPARATOR, NUMERICTHOUSANDSEPARATOR) and only the decimals needed, max 2 (eg. 37.5 > "37,5", 2000 > "2.000").
     * 
     * @param string $format    Format mask (empty string = default format)
     * @param mixed $value      Value to format
     * @return string           Formatted value
     */
    public function FormatChartValue(string $format, $value): string
    {
        if ($format != '') {
            return $this->FormatValue($format, $value);
        }
        $value = (float)$value;
        if (abs($value) < 1e-9) {
            $value = 0.0;           // Avoids "-0" (rounding errors of the axis steps)
        }
        $decimals = 0;
        while ($decimals < 2 && abs(round($value, $decimals) - $value) > 1e-9) {
            $decimals++;
        }
        return number_format($value, $decimals, (string)$this->GetVar('NUMERICDECIMALSEPARATOR', ','), (string)$this->GetVar('NUMERICTHOUSANDSEPARATOR', '.'));
    }

    /**
     * Returns the height (user units, eg. mm) of a single line of text printed with the font, including the cell paddings
     * 
     * @param PDFFontSettings $font     Font settings
     * @return float                    Line height
     */
    public function GetFontLineHeight(PDFFontSettings $font): float
    {
        return $this->pdf->getCellHeight($font->size / $this->pdf->getScaleFactor());
    }

    // ***************************

    public function GetDefaultLine() : PDFLineSettings
    {
        return $this->line;
    }

    // ***************************

    /**
     * Set a variabile key (UPPERCASE) and value. The variable key will be dinamically replaced by it's value in the report. Eg. {MYLABEL} -> "Hello word!"
     * 
     * @access public
     * @param string $varkey                Variable key, UPPERCASE format, without {}
     * @param object $varvalue              Variable value
     * @param bool $overwrite               true : if var exits overwrite it, false : if var exit do not change var value
     * @return bool                         True when variabile is been recorded successfully, false otherwise
     */
    public function SetVar($varkey, $varvalue, bool $overwrite = true)
    {
        if (strlen(trim($varkey)) > 0) {
            $varkey = strtoupper(trim($varkey));
            $varkey = str_ireplace('{', '', $varkey);
            $varkey = str_ireplace('}', '', $varkey);
            // Standard user var or system var
            if ($overwrite || (!$overwrite && !array_key_exists($varkey, $this->varList))) {
                $this->varList[$varkey] = $varvalue;
            }
            return true;
        }
        return false;
    }

    // ***************************

    /**
     * Get variabile value by key
     * 
     * @access public
     * @param string $varkey                Variable key, UPPERCASE format, without {}
     * @param object $defaultValue          Variable default value if key is not found
     * @return object                       Variable value or default value
     */
    public function GetVar($varkey, $defaultValue = '')
    {
        if (strlen(trim($varkey)) > 0) {
            $varkey = strtoupper(trim($varkey));
            $varkey = str_ireplace('{', '', $varkey);
            $varkey = str_ireplace('}', '', $varkey);
            // Get standard user var or system var value
            if (array_key_exists($varkey, $this->varList)) {
                return $this->varList[$varkey];
            } else {
                return $defaultValue;
            }
            
        }
        return $defaultValue;
    }

    // ***************************

    private function InitializeSystemVar() : void 
    {
        $this->SetVar('CURRENCYSYMBOL', ' €');
        $this->SetVar('NUMERICSYMBOL', '');
        $this->SetVar('CURRENCYDECIMALCOUNT', 2);
        $this->SetVar('NUMERICDECIMALCOUNT', 2);
        $this->SetVar('NUMERICDECIMALSEPARATOR', ',');
        $this->SetVar('NUMERICTHOUSANDSEPARATOR', '.');
        
        // TODO: Add here initialization for any new system var
        
    }

    // ***************************

    /**
     * Set all variabile key (UPPERCASE) and value from an associate array. The variable key will be dinamically replaced in the report by it's value. Eg. {MYLABEL} -> "Hello word!"
     * 
     * @access public
     * @param array $varkeyValueList        Associative array : key (var name) > value (var value)). Variable key : UPPERCASE format, without {}
     * @param bool $overwrite               true : if var exits overwrite it, false : if var exit do not change var value
     * @return bool                         True when all variabiles are been recorded successfully, false otherwise
     */
    public function SetVars(array $varkeyValueList, bool $overwrite = true)
    {
        $okCount = 0;
        foreach ($varkeyValueList as $varkey => $varvalue) {
            if ($this->SetVar($varkey, $varvalue, $overwrite))
                $okCount++;
        }
        return ($okCount == count($varkeyValueList));
    }

    // ***************************

    /**
     * Set for a section the query used to retrive data for the report (using ? placeholders 
     * for arguments parameters) and the query parameters array
     * 
     * @access public
     * @param string $sectionId             Section Id (identity key)
     * @param object $dataProvider          Data provider (a class that implements DataProviderInterface)
     * @param PDFPageSettings $page         Page settings
     * @return PDFReportSection             PDFReportSection object
     */
    public function SetSection(string $sectionId, $dataProvider = null, $page = null) : PDFReportSection
    {
        // Add a new section or update existing section
        $section = new PDFReportSection($sectionId, $dataProvider, $page);
        $this->sections[$sectionId] = $section;
        PDFLog::Write("SetSection:[$sectionId]");
        $section->Reset();
        return $section;
    }

    // ***************************

    /**
     * Set for a datalist the query used to retrive data for the chart objects (using ? placeholders 
     * for arguments parameters) and the query parameters array
     * 
     * @access public
     * @param string $datalistId            Datalist Id (identity key)
     * @param object $dataProvider          Data provider (a class that implements DataProviderInterface)
     * @return PDFDatalist                  PDFDatalist object
     */
    public function SetDatalist(string $datalistId, $dataProvider = null) : PDFDatalist
    {
        // Add new datalist or update existing datalist
        $datalist = new PDFDatalist($datalistId, $dataProvider);
        $this->datalist[$datalistId] = $datalist;
        PDFLog::Write("SetDatalist:[$datalistId]");
        $datalist->Reset();
        return $datalist;
    }

    // ***************************

    /**
     * Set the data rows of a table (version 1.0.13). The rows set here are used instead of the <datalist> or <rows>
     * element of the table.
     *
     * @access public
     * @param string $tableId               Table id (id attribute of the <table> element)
     * @param array $rows                   Data rows, each row is an associative array : field name => value
     * @return void                         No return
     */
    public function SetTableData(string $tableId, array $rows): void
    {
        $this->tableData[strtolower(trim($tableId))] = array_values($rows);
    }

    // ***************************

    /**
     * Set the sectionName session as the current session (called when "session" build starts)
     * Returns the total number of records to process, return 0 when no data are available 
     * 
     * @access private
     * @throws Exception 		            Raise an exception for invalid/missing section attributes
     * @param array $section                Array representing the section extracted from the XML template
     * @return PDFReportSection             PDFReportSection object
     */
    private function StartSection($section) : PDFReportSection
    {
        // Validazione Id sezione
        $sectionId = $this->LoadValue($section, 'id');
        if ($sectionId == '') {
            // Error
            throw new \Exception('PDFReport.StartSection() : Invalid XML section format, missing id attribute.');
        }
        PDFLog::Write("StartSection-Begin:[$sectionId]");
        
        $this->currentSectionId = $sectionId;
        // Check if there is a defined section, otherwise it automatically adds it to the list
        if (!array_key_exists($sectionId, $this->sections)) {
            // Add a new section without data query
            $sec = $this->SetSection($sectionId);
        } else {
            $sec = $this->sections[$sectionId];
        }
        // Set section parameters
        $sec->y_start = $this->LoadValue($section, 'y_start', $sec->y_start);               // Y position of the section start printing (where the first line is printed)
        $sec->row_height = $this->LoadValue($section, 'row_height', $sec->row_height);      // Height of a single row. Each time a new data row is read, a new print row is added until the y_end OR rows_count condition is reached.
        $sec->y_end = $this->LoadValue($section, 'y_end', $sec->y_end);                     // Maximum section height. If the printed sequence of lines (rows) exceeds this, a page break is performed.
        $sec->rows_count = $this->LoadValue($section, 'rows_count', $sec->rows_count);      // Maximum lines (rows) per page counter. Alternative to y_end. When one of the two conditions is met, a page break is performed.
        $sec->columns = $this->LoadValue($section, 'columns', $sec->columns);               // Columns (version 1.0.12): rows_count x columns data rows on each page, from left to right
        $sec->column_width = $this->LoadValue($section, 'column_width', $sec->column_width); // Distance between the columns (mm)
        
        // Section page (optional, if set a new page is created each time a new section starts)
        $section_page_node = $this->LoadNode($section, 'page', []);      
        if (count($section_page_node) > 0) {
            $sec->page = $this->ProcessPage('', $section_page_node, false);
        }

        if (is_null($sec->row)) {
            $sec->setQuery($this->ReplaceTags($sec->getQueryRaw()));
            $sec->ExecuteQuery();
        }
        PDFLog::Write("StartSection-End:[$sectionId]");
        return $sec;
    }

    // ***************************

    /**
     * Returns the current section (or null if not available)
     * 
     * @access private
     * @return object|null                  PDFReportSection object or null if section is not available
     */
    private function GetCurrentSection() : ?PDFReportSection
    {
        if (strlen($this->currentSectionId) > 0 && array_key_exists($this->currentSectionId, $this->sections))
            return $this->sections[$this->currentSectionId];
        else
            return null;
    }

    // ***************************

    /**
     * Returns true if the string contains at least one tag in the format {tag_name}
     * 
     * @access private
     * @param string $strWithTags           Source string to analyze to find out if it contains one or more tags
     * @return bool                         true: one of more tags found into source string parameter, false: no tags found
     */
    private function TagsExists($strWithTags)
    {
        return (substr_count($strWithTags, '{') > 0 && substr_count($strWithTags, '}') > 0);
    }

    // ***************************

    /**
     * Returns the source string with any tags present replaced with their current values
     * 
     * @access private
     * @param string $strWithTags           Source string with any tags to be processed
     * @return string                       Source string with any tags present replaced with their current values
     */
    private function ReplaceTags($strWithTags)
    {
        $sRet = $strWithTags;
        if (!$this->TagsExists($sRet)) return $sRet;       // No tags to replace
        // Replace system var
        $sRet = str_ireplace('{CURRENTDATE}', date('d/m/Y'), $sRet);
        $sRet = str_ireplace('{CURRENTTIME}', date('H:i:s'), $sRet);
        $sRet = str_ireplace('{PAGEINDEX}', $this->pageIndex, $sRet);
        $sRet = str_ireplace('{PAGECOUNT}', $this->totalPages ?? $this->pageCount, $sRet);     // Total pages (see BuildReport)
        // $sRet = str_ireplace('{ROOT}', base_path() . DIRECTORY_SEPARATOR, $sRet);
        // $sRet = str_ireplace('{CURRY}', $this->currY, $sRet);
        $sRet = str_ireplace('{RAND1}', random_int(1, 9), $sRet);
        $sRet = str_ireplace('{RAND2}', random_int(10, 99), $sRet);
        $sRet = str_ireplace('{RAND3}', random_int(100, 999), $sRet);
        $sRet = str_ireplace('{RAND4}', random_int(1000, 9999), $sRet);
        $sRet = str_ireplace('{RAND5}', random_int(10000, 99999), $sRet);
        $sRet = str_ireplace('{RAND6}', random_int(100000, 999999), $sRet);
        $sRet = str_ireplace('{RAND7}', random_int(1000000, 9999999), $sRet);
        $sRet = str_ireplace('{RAND8}', random_int(10000000, 99999999), $sRet);

        // TODO: Add more str_ireplace commands here to manage further new CONSTANT tags...

        // Replace tags using associative array varList
        foreach ($this->varList as $varkey => $varvalue) {
            $sRet = str_ireplace('{' . $varkey . '}', $varvalue, $sRet);
        }
        if (!$this->TagsExists($sRet)) return $sRet;       // All tags resolved, exit

        // Special tag {Y} and database fields : 
        // {field_name}                         Look for field name in the current active section
        // {section_name.field_name}            Look for field name in a specific section name
        $section = $this->GetCurrentSection();
        if ($section != null) {
            $sRet = str_ireplace('{Y}', $section->CurrentY(), $sRet);
            
            $rec = $section->row;
            //$rec = $section->getCurrentRow();

            if ($rec != null) {
                foreach ($rec as $key => $value) {
                    if ($value === null)
                        $value = '';
                    $sRet = str_ireplace('{' . $key . '}', $value, $sRet);
                }
            }
        }
        if (!$this->TagsExists($sRet)) return $sRet;       // All tags resolved, exit
        // Look for field name in a specific section name, eg. : {invoice_row.article_code}
        foreach ($this->sections as $sectionkey => $section) {
            $rec = $section->row;
            //$rec = $section->getCurrentRow();
            
            if ($rec == null) continue;
            foreach ($rec as $fieldkey => $fieldvalue) {
                if ($fieldvalue === null)
                    $fieldvalue = '';
				// Section data field
				$sRet = str_ireplace('{' . $sectionkey . '.' . $fieldkey . '}', $fieldvalue, $sRet);
            }
        }
        // Look for field name in a specific datalist using id, eg. : {ch1.label}
        foreach ($this->datalist as $datalistkey => $datalist) {
            $rec = $datalist->row;
            if ($rec == null) continue;
            foreach ($rec as $fieldkey => $fieldvalue) {
                if ($fieldvalue === null)
                    $fieldvalue = '';
				// Datalist data field
				$sRet = str_ireplace('{' . $datalistkey . '.' . $fieldkey . '}', $fieldvalue, $sRet);
            }
        }
        // Look for field name in the row of the table being printed, eg. : {t1.amount} (version 1.0.13)
        if ($this->tableRow !== null) {
            $prefix = '{' . $this->tableRow['id'] . '.';
            foreach ($this->tableRow['row'] as $fieldkey => $fieldvalue) {
                if (is_array($fieldvalue)) continue;
                $sRet = str_ireplace($prefix . $fieldkey . '}', (string)($fieldvalue ?? ''), $sRet);
            }
        }
		// Look for constant name in a specific section name, eg. : {invoice_header.PAGEINDEX}
        foreach ($this->sections as $sectionkey => $section) {
			$key = '{' . $sectionkey . '.PAGEINDEX}';
			if (substr_count($strWithTags, $key) > 0) {
				$pageIndex = $section->GetPageIndex();
				$sRet = str_ireplace($key, $pageIndex, $sRet);
			}
        }
		
        return $sRet;
    }

    // ***************************

    /**
     * Convert an XML object to an associative array
     * 
     * @access private
     * @param object $xmlObject             XML object 
     * @param string $prefix	            Associative array key prefix (optional) 
     * @return array                        Associative array with XML data
     */
    private function xmlToCustomArray($xmlObject, $prefix = '') 
    {
        $array = [];
        $attributeIndex = 0;
    
        // Add element attributes
        foreach ($xmlObject->attributes() as $attrName => $attrValue) {
            $k = strtolower($prefix . $attrName . '.' . $attributeIndex);
            $array[$k] = (string)$attrValue;
            $attributeIndex++;
        }
    
        // Add text value, if present
        $textValue = trim((string)$xmlObject);
        if (!empty($textValue) || $textValue === '0') {
            $k = strtolower($prefix . 'value.' . $attributeIndex);
            $array[$k] = $textValue;
        }
    
        // Manage child nodes
        $childIndex = 1;
        foreach ($xmlObject as $key => $value) {
            $keyWithSuffix = strtolower($prefix . $key . '.' . $childIndex);
    
            if ($value->count()) {
                // If the node has children, call this function recursively
                $childArray = $this->xmlToCustomArray($value);
    
                // If the result is an array with only one "value" element, simplify
                if (count($childArray) === 1 && isset($childArray['value.0'])) {
                    $array[$keyWithSuffix] = $childArray['value.0'];
                } else {
                    $array[$keyWithSuffix] = $childArray;
                }
            } else {
                // If the node has no children, manage value and attributes
                $childArray = [];
                foreach ($value->attributes() as $childAttrName => $childAttrValue) {
                    $k = strtolower($childAttrName . '.0');
                    $childArray[$k] = (string)$childAttrValue;
                }
    
                $childTextValue = trim((string)$value);
                if (!empty($childTextValue) || $childTextValue === '0') {
                    $childArray['value.0'] = $childTextValue;
                }
    
                // If the array contains only the value, simplify
                if (count($childArray) === 1 && isset($childArray['value.0'])) {
                    $array[$keyWithSuffix] = $childArray['value.0'];
                } else {
                    $array[$keyWithSuffix] = $childArray;
                }
            }
    
            $childIndex++;
        }
    
        // If the current array has only one element "value.0", simplify
        if (count($array) === 1 && isset($array[$prefix . 'value.' . $attributeIndex])) {
            $k = strtolower($prefix . 'value.' . $attributeIndex);
            return $array[$k];
        }
    
        return $array;
    }
    
    

    // ***************************

    /**
     * Set the XML report template into private property "xmlTemplate" (xml string) and "template" array
     * 
     * @access public
     * @throws Exception 		            Raise an exception if the XML template string is missing or not valid
     * @param string $xmlTemplate			XML template string to use
     * @return void                         No return
     */
    public function SetTemplate(string $xmlTemplate = '')
    {
        PDFLog::Write("SetTemplate-Start");
        // Validating property
        if ($xmlTemplate == '')
            $xmlTemplate = trim($this->xmlTemplate);
        if (strlen($xmlTemplate) > 0)
            $this->xmlTemplate = trim($xmlTemplate);
        if (strlen($this->xmlTemplate) == 0)
            // Error
            throw new \Exception('PDFReport.SetTemplate() : Missing XML template string');
        // Set template from XML template string
        $previousUseErrors = libxml_use_internal_errors(true);          // Collect XML errors instead of raising PHP warnings
        $xmlObject = simplexml_load_string($this->xmlTemplate);
        $xmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);
        if ($xmlObject === false) {
            // Error : invalid XML (report the first parsing error)
            $msg = 'PDFReport.SetTemplate() : Invalid XML template';
            if (count($xmlErrors) > 0) {
                $msg .= ' - line ' . $xmlErrors[0]->line . ', column ' . $xmlErrors[0]->column . ': ' . trim($xmlErrors[0]->message);
            }
            throw new \Exception($msg);
        }
        //$json = json_decode(json_encode((array)$xmlObject), true);
        //$this->template = array($xmlObject->getName() => $json);
        $this->template = [$xmlObject->getName() => $this->xmlToCustomArray($xmlObject)];

        if (!array_key_exists('pdf', $this->template))
            // Error
            throw new \Exception('PDFReport.SetTemplate() : Invalid XML template format, missing main [pdf] root key tag');
        $this->template = $this->template['pdf'];        // Get data from main root key
        PDFLog::Write("SetTemplate-End");
    }

    // ***************************

    /**
     * Load the XML report template file into private property "xmlTemplate" (xml string) and "template" array
     * 
     * @access public
     * @throws Exception 		            Raise an exception if the XML template file is missing or not readble
     * @param string $xmlTemplateFileName	XML template file name to load
     * @return void                         No return
     */
    public function LoadTemplate($xmlTemplateFileName = '')
    {
        // Validating property
        if ($xmlTemplateFileName == '')
            $xmlTemplateFileName = trim($this->xmlTemplateFileName);
        if (strlen($xmlTemplateFileName) > 0)
            $this->xmlTemplateFileName = trim($xmlTemplateFileName);
        if (strlen($this->xmlTemplateFileName) == 0)
            // Error
            throw new \Exception('PDFReport.LoadTemplate() : XML template file name not set');
        // Load XML template from file
        if (is_readable($this->xmlTemplateFileName)) {
            $xml = file_get_contents($this->xmlTemplateFileName);
            $this->SetTemplate($xml);
        } else {
            // Error
            throw new \Exception('PDFReport.LoadTemplate() : XML template file not found or not readable [' . $this->xmlTemplateFileName . ']');
        }
    }

    // ***************************

    /**
     * Creates (and automatically downloads, if required) the PDF report file
     *
     * @access public
     * @return string                       The document when the output destination is "S" (PDF as string) or "E" (base64 email attachment), empty string otherwise
     */
    public function BuildReport(): string
    {
        // {PAGECOUNT} : the total number of pages is known only at the end, so the report is built twice. The first pass
        // only counts the pages (no output), the second one prints the document. Templates without {PAGECOUNT} are built once.
        $this->totalPages = null;
        if ($this->UsesPageCount()) {
            PDFLog::Write("BuildReport-PageCount-Pass");
            $state = $this->SaveBuildState();
            $this->countingPass = true;
            try {
                $this->RunBuild();
                $this->totalPages = $this->pdf->getNumPages();
            } finally {
                $this->countingPass = false;
                $this->RestoreBuildState($state);
            }
        }
        try {
            return $this->RunBuild();
        } finally {
            $this->totalPages = null;
        }
    }

    // ***************************

    // true if the template or a variable contains {PAGECOUNT}
    private function UsesPageCount(): bool
    {
        if (stripos($this->xmlTemplate, '{PAGECOUNT}') !== false) return true;
        foreach ($this->varList as $value) {
            if (is_string($value) && stripos($value, '{PAGECOUNT}') !== false) return true;
        }
        return false;
    }

    // Settings changed while the report is built: saved before the first pass and restored before the second one
    private function SaveBuildState(): array
    {
        return [
            'varList' => $this->varList,
            'page' => clone $this->page,
            'font' => clone $this->font,
            'line' => clone $this->line,
            'barcode' => clone $this->barcode,
            'fill' => clone $this->fill,
            'opacity' => $this->opacity,
            'textFit' => $this->textFit,
        ];
    }

    private function RestoreBuildState(array $state): void
    {
        $this->varList = $state['varList'];
        $this->page = clone $state['page'];
        $this->font = clone $state['font'];
        $this->line = clone $state['line'];
        $this->barcode = clone $state['barcode'];
        $this->fill = clone $state['fill'];
        $this->opacity = $state['opacity'];
        $this->textFit = $state['textFit'];
        $this->pageIndex = 0;
        $this->pageCount = 0;
        $this->prevSec = null;
        $this->currentSectionId = '';
        $this->outputData = '';
        $this->tables = [];
        $this->tableRow = null;
        // The data providers are executed again in the second pass
        foreach ($this->sections as $section) $section->Reset();
        foreach ($this->datalist as $datalist) $datalist->Reset();
    }

    // ***************************

    // Builds the report (one pass)
    private function RunBuild(): string
    {
        PDFLog::Write("BuildReport-Begin");
        $this->outputData = '';
        $this->tables = [];
        if ($this->template == null) {
            // Error
            throw new \Exception('PDFReport.BuildReport() : Missing XML template. Use LoadTemplate or SetTemplate before to run this method.');
        }
        $template = $this->template;
                
        // Load the "default_page" block and initialize the PDF document
		if ($this->ValueExists($template, 'default_page')) {
			$default_page_node = $this->LoadNode($template, 'default_page', []);
			$this->page->Initialize($this->LoadValue($default_page_node, 'format', 'A4'), 
                                    $this->LoadValue($default_page_node, 'orientation', 'P'), 
                                    $this->LoadValue($default_page_node, 'unit', 'mm'), 
                                    $this->LoadValue($default_page_node, 'width', 210), 
                                    $this->LoadValue($default_page_node, 'height', 297));
		}
        
        // Initiliza TCPDF with standard page size or custom page size
        $page_format = $this->page->format;
        if ($this->page->format == 'C') {
            // Custom page size
            $page_format = [ $this->page->width, $this->page->height ];
        }
        $this->pdf = new \TCPDF(
            $this->page->orientation,
            $this->page->unit,
            $page_format,
            true,
            'UTF-8',
            false);
        
        $this->pdf->setAutoPageBreak(false); 
        
		if ($this->ValueExists($template, 'doc_info')) {
			$info = $this->LoadNode($template, 'doc_info', []);
			$this->pdf->SetCreator($this->LoadValue($info, 'creator', '', false, true));
			$this->pdf->SetAuthor($this->LoadValue($info, 'author', '', false, true));
			$this->pdf->SetTitle($this->LoadValue($info, 'title', '', false, true));
			$this->pdf->SetSubject($this->LoadValue($info, 'subject', '', false, true));
			$this->pdf->SetKeywords($this->LoadValue($info, 'keywords', '', false, true));
		}
		

        $this->pdf->setFontSize($this->font->size);

        // $this->pdf->SetMargins(PDF_MARGIN_LEFT, 1, PDF_MARGIN_RIGHT);
        $this->pdf->setPrintHeader(false);      // Disable automatic headers
        $this->pdf->setPrintFooter(false);

        // Load "content" blocks
        $this->contents = $this->LoadAllContents($template);
        // Process all "section" blocks (which contain references to "content" blocks to be rendered in the PDF)
        foreach ($template as $key => $element) {
            $subKey = explode('.', $key)[0];
            switch ($subKey) {
                case 'section':
                    $this->ProcessSection($template, $element);
                    break;
            }
        }
        PDFLog::Write("BuildReport-End");
        return $this->outputData;
    }

    // ***************************

    /**
     * Process a section that tipically contains contents to be print and, optionally, a sub-section
     * 
     * @access private
     * @throws Exception 		            Raise an exception for invalid XML template
     * @param string template			    XML section from template
     * @return void                         No return
     */
    private function ProcessSection($template, $section)
    {
        PDFLog::Write("ProcessSection-Begin");

        $sec = $this->StartSection($section);

        // Section with a data provider and no data rows : nothing to print (sections without data provider are printed once)
        if ($sec->HasDataProvider() && $sec->row === null) {
            $this->prevSec = null;
            PDFLog::Write("ProcessSection-End:[" . $sec->id . "] no data, section skipped");
            return;
        }

        if ($this->prevSec != null && $this->prevSec->id == $sec->id) {
            $this->prevSec = null;
        }

        $lastFetchCount = -1;
        $stallCount = 0;
        $nestedPending = false;         // true : the nested section stopped at the end of the page and has more rows to print
        do {
            // Loop safety: every iteration must read at least one new record (in this section or in a nested section)
            if (PDFReportSection::$fetchCount == $lastFetchCount) {
                $stallCount++;
                if ($stallCount > 10) throw new \Exception('PDFReport.ProcessSection() : Recursive loop safety system activated, no new data read in section [' . $sec->id . ']');
            } else {
                $stallCount = 0;
                $lastFetchCount = PDFReportSection::$fetchCount;
            }

            // Add new page (if required). The rows of the nested section that did not fit in the page continue on a new page:
            // with the page settings of this section, or with the default page settings if this section has no page element
            if ($sec->page != null)
                $this->PdfAddPage($sec->page);
            elseif ($nestedPending)
                $this->PdfAddPage($this->page);
            
            // Valid "section" element (it is an array with id attribute valued and section defined), process it 
            foreach ($section as $key => $element) {
                $subKey = explode('.', $key)[0];
                switch ($subKey) {
                    case 'rem':
                    case 'comment':
                        // Do not process comments
                        break;

                    case 'id':
                    case 'y_start':
                    case 'row_height':
                    case 'y_end':
                    case 'rows_count':
                    case 'columns':
                    case 'column_width':
                    case 'page':
                        // Valid section attributes, do nothing at this level (they are handled in : ProcessSection > StartSection)
                        break;

                    case 'print_content':
                        $this->ProcessContent($element);
                        break;
                    case 'output':
						$this->ProcessOutput($key, $element);
                        break;
                    case 'section':
                        // Process all subsections contained in the current section
                        if (is_array($element) && array_is_list($element)) {
                            // TODO: To allow Multiple nested sections a section push/pop queue must be developer to replace simple $prevSec property (previous section)
                            //foreach ($element as $sub_section)
                            //    $this->ProcessSection($template, $sub_section, $contents);
                            // Error
                            throw new \Exception('PDFReport.ProcessSection() : Multiple nested sections are not allowed, only one single section allowed within the current section [' . $sec->id . ']');
                        }
                        else
                            $this->ProcessSection($template, $element);
                        break;
                    case 'var':
                    case 'setvar':
                    case 'set_var':
                        $this->ProcessVar($key, $element);
                        break;
                    default:
                        // Error
                        throw new \Exception('PDFReport.ProcessSection() : Unsupported XML section element [' . $key . ']');
                        break;
                }
            }
            $nestedPending = ($this->prevSec != null && $this->prevSec->id != $sec->id && !$this->prevSec->EndOfData());
            if ($this->prevSec == null || ($this->prevSec->id != $sec->id && $this->prevSec != null && $this->prevSec->EndOfData())) {
                $sec->NextRecord();  
            }
            // A section without data provider is printed once, and again for each page of its nested section
        } while (!$sec->EndOfPage() || (!$sec->HasDataProvider() && $nestedPending));
        
        if ($sec->EndOfData()) {
            $this->prevSec = null;
        } else {
            $sec->ResetPageBreak();
            $this->prevSec = $sec;
        }

        PDFLog::Write("ProcessSection-End");
    }

    // ***************************

    /**
     * Process a content and print PDF objects like : box, line, circle, barcode, image, ...
     * 
     * @access private
     * @throws Exception 		            Raise an exception for invalid XML template
     * @param string template			    XML section from template
     * @return void                         No return
     */
    private function ProcessContent($print_content)
    {
        $id_content = $this->LoadValue($print_content, 'value', $print_content, true);
        if (!array_key_exists($id_content, $this->contents)) {
            // Error
            throw new \Exception('PDFReport.ProcessContent() : Missing XML content element [' . $id_content . ']');
        }
        $x_offset = $this->LoadValue($print_content, 'x', 0);       // Additional x and y offset (optional values)
        $y_offset = $this->LoadValue($print_content, 'y', 0);
        $sec = $this->GetCurrentSection();
        if ($sec != null) {
            $x_offset += $sec->OffsetX();                           // Adds x-offset of the current column (section with more columns)
            $y_offset += $sec->OffsetY();                           // Adds y-offset (optional) of the current section being processed
        }
        // Content printed after a table (version 1.0.13), eg. <print_content after="t1" gap="5" height="35">notes</print_content>
        $afterTable = strtolower(trim((string)$this->LoadValue($print_content, 'after', '')));
        if ($afterTable !== '') {
            $y_offset += $this->PlaceContentAfterTable($afterTable, $print_content);
        }
        $content = $this->contents[$id_content];
        // Process content elements (PDF document objects)
        foreach ($content as $key => $element) {
            // Manage here PDF document element generation
            // TODO: Add management of each new item here
            $subKey = explode('.', $key)[0];
            switch (strtolower($subKey)) {
                case 'rem':
                case 'comment':
                    // Do not process comments
                    break;
                case 'id':
                    // TODO: Process all attributes
                    break;
                case 'page':
                    // Add a new page to the document
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessPage($key, $element, true);
                    break;
                case 'line':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessLine($key, $element, $x_offset, $y_offset);
                    break;
                case 'text':
                case 'box':
                    // text (alias of box)
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessBox($key, $element, $x_offset, $y_offset);
                    break;
                case 'textfit':
                    // Current text fit into box
                    $this->ProcessTextFit($key, $element);
                    break;
                case 'rectangle':
                case 'rect':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessRectangle($key, $element, $x_offset, $y_offset);
                    break;
                case 'piechart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessPieChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'singlebarchart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessSingleBarChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'barchart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessBarChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'linechart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessLineChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'gaugechart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessGaugeChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'kpichart':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessKpiChart($key, $element, $x_offset, $y_offset);
                    break;
                case 'table':
                    // Table (version 1.0.13)
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessTable($key, $element, $x_offset, $y_offset);
                    break;
                case 'font':
					$this->font = $this->ProcessFont($key, $element);
					$this->PdfSetFont($this->font);
                    break;
                case 'linestyle':
                    $this->ProcessLineStyle($key, $element, true, true);
                    break;
                case 'circle':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessCircle($key, $element, $x_offset, $y_offset);
                    break;
                case 'barcode':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessBarcode($key, $element, $x_offset, $y_offset);
                    break;
                case 'image':
                    if ($this->EvaluateCondition($this->LoadValue($element, 'printif', '')))
                        $this->ProcessImage($key, $element, $x_offset, $y_offset);
                    break;
                case 'fill':
                case 'fillstyle':    
                    $this->ProcessFill($key, $element, true, true);
                    break;
                case 'opacity':
                case 'alphacolor':
                case 'alpha':
                    $this->ProcessOpacity($key, $element);
                    break;
                case 'var':
                case 'setvar':
                case 'set_var':
                    $this->ProcessVar($key, $element);
                    break;
                
                default:
                    // Error
                    throw new \Exception('PDFReport.ProcessContent() : Unsupported XML content element [' . $key . ']');
                    break;
            }
        }
    }
	
	// ***************************

    /**
     * Generate PDF file
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with output settings
     * @return void                         No return (the document returned by the "S" and "E" destinations is stored into outputData property)
     */
	private function ProcessOutput($key, $element)
	{
		if ($this->countingPass) return;                     // First pass of BuildReport: only counts the pages
		$fname = 'document_' . date('Ymd_His') . '.pdf';
		$fname = $this->LoadValue($element, 'name|filename', $fname, true, true);
		$dest = strtoupper($this->LoadValue($element, 'dest|destination', 'I'));
		$this->outputData = (string)$this->pdf->Output($fname, $dest);
	}
	
    // ***************************

    /**
     * Generate PDF file
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with alpha color value (1=opaque, ... ,0=transparent)
     * @return void                         No return
     */
	private function ProcessOpacity($key, $element) : void
    {
		$alpha = $this->LoadValue($element, 'value', 1.0, true);
        if ($alpha < 0.0) $alpha = 0.0;
        if ($alpha > 1.0) $alpha = 1.0;
        $this->opacity = $alpha;
		$this->pdf->SetAlpha($alpha);
	}

    // ***************************

    /**
     * Generate PDF file
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with text fit default value: None, Auto (default), Truncate, Resize
     * @return void                         No return
     */
	private function ProcessTextFit($key, $element) : void
    {
		$textFitCode = $this->LoadValue($element, 'value', 'Auto', true);
        $this->textFit = $this->NormalizeTextFit($textFitCode);
	}

	// ***************************
	
    /**
     * Add a new page
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with page settings
     * @return PDFPageSettings              Returns the PDFPageSettings object (if a setting is not found, the default page setting will be used)
     */
	private function ProcessPage($key, $element, $addPageToDocument = true)
	{
        $format = $this->LoadValue($element, 'format', $this->page->format);
		$orientation = $this->LoadValue($element, 'orientation', $this->page->orientation);
		$unit = $this->LoadValue($element, 'unit', $this->page->unit);
        $width = $this->LoadValue($element, 'width', $this->page->width);                       // width and height for custom format
        $height = $this->LoadValue($element, 'height', $this->page->height);
        $page = new PDFPageSettings($format, $orientation, $unit, $width, $height);
        if ($addPageToDocument) {
            $this->PdfAddPage($page);
        }
        return $page;
	}

    // ***************************

    /**
     * Print a new line
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with line settings (style and position)
     * @return void                         No return
     */
	private function ProcessLine($key, $element, $x_offset, $y_offset)
	{
        // Line position
        $box = $this->processBoxSettings('ProcessLine', $element, $x_offset, $y_offset);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

		// Line style : width, color, dash, ...
        $line = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
            $line = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}
		
		/* Orientation:
			HorizontallyTop		- HT  
			HorizontallyBottom	- HB
			VerticallyLeft		- VL
			VerticallyRight		- VR
			DiagonallyBackward	- DB (\) - Default
			DiagonallyForward	- DF (/)
		*/
		$orientation = strtolower($this->LoadValue($element, 'orientation', 'DB', false));      // Optional 
		switch ($orientation)
		{
			case 'horizontallytop':
			case 'ht':
				$this->PdfLine($x1, $y1, $x2, $y1, $line);
				break;
			case 'horizontallybottom':
			case 'hb':
				$this->PdfLine($x1, $y2, $x2, $y2, $line);
				break;
			case 'verticallyleft':
			case 'vl':
				$this->PdfLine($x1, $y1, $x1, $y2, $line);
				break;		
			case 'verticallyright':
			case 'vr':
				$this->PdfLine($x2, $y1, $x2, $y2, $line);
				break;
			case 'diagonallyforward':
			case 'df':
				$this->PdfLine($x1, $y2, $x2, $y1, $line);
				break;	
			default:
				// DiagonallyBackward - DB
				$this->PdfLine($x1, $y1, $x2, $y2, $line);
				break;
		}
		
	}

	// ***************************
	
    /**
     * Print a new box (rectangle) with text (optional) inside. Text exceeding the containing rectangle is automatically cut off.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with box settings (style, position and text)
     * @return void                         No return
     */
	private function ProcessBox($key, $element, $x_offset, $y_offset)
	{
		//var_dump($key);
		//var_dump($element);
		//die();
		
		// Print area
        $box = $this->processBoxSettings('ProcessBox', $element, $x_offset, $y_offset);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        // Border
		$border = $this->LoadValue($element, 'border', 1, false, true);
        
        // Format mask
        $valueFormat = $this->LoadValue($element, 'valueformat|format|valuemask|mask', '', false);

        // Text
		$text = $this->LoadValue($element, 'text', '', false, true);        // Replace placeholders {id.xxx} with data
		if (is_array($text)) 
			$text = '';
        if (!empty($valueFormat) && !empty($text)) {
            $text = $this->FormatValue($valueFormat, $text);                // Format value
        }
		
		// Text Align (horizontal / vertical)
		$horizalign = $this->LoadValue($element, 'align|horizalign|textalign|texthorizalign', 'L');		// L - left, C - center, R - right, J - justify
		$vertalign = $this->LoadValue($element, 'vertalign|textvertalign', 'T');						// T - top , M - middle (C - center), B - bottom
		
        // Font (optional, use default font if custom font is not set)
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'font', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);
		}
		
		// Line style : width, color, dash, ...
        $line = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
            $line = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}
		
		// Fill style and color/s
		$fill = $this->fill;
		$fill_element = $this->LoadValue($element, 'fillstyle|fill', []);
        if (count($fill_element) > 0) {
            $fill = $this->ProcessFill('', $fill_element, false, false);
		}
		
        // Other properties
        $rotateAngle = $this->LoadValue($element, 'rotate|rotateangle', 0.0);
		
		// Print box
		$this->PdfBox($x1, $y1, $x2, $y2, $text, $font, $horizalign, $vertalign, $border, $line, $fill, $rotateAngle, $box->textFit);
		
	}

    // ***************************
	
    /**
     * Print a pie/ring chart
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with pie chart settings (style, position, data sector, ..)
     * @return void                         No return
     */
	private function ProcessPieChart($key, $element, $x_offset, $y_offset) : void
	{
		//var_dump($key);
		//var_dump($element);
		//die();
		
		// Font (optional, use default font if custom font is not set)
        /*
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'font', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);
		}
		*/

		// Pie chart container, chart size (radius) and style
        $box = $this->processBoxSettings('ProcessPieChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $border = $this->LoadValue($element, 'border', 0);
        $radius = $this->LoadValue($element, 'r|radius', 0);                    // r=0 : Auto calculate PieChart radius to fill container area
		$style = strtoupper($this->LoadValue($element, 'style', 'DONUTS'));     // DONUTS = Ring style
        
        // Legend settings
        $legendSettings = new PDFLegendSettings(0, 0, 0, 0, 0, false);
        $legend_element = $this->LoadValue($element, 'legend', []);     // legend settings
		if (count($legend_element) > 0) {
			$legendSettings = $this->ProcessLegend('', $legend_element, $x_offset, $y_offset, $x1, $y1, $x2, $y2);
		}
        
        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

        // Chart data items
        $dataItems = $this->LoadDataItems($element);

		// PieChart
		$chart = new PDFPieChart($x1, $y1, $x2, $y2, $radius, $border, $style, $legendSettings, $dataItems);
        $showTotal = strtolower(trim($this->LoadValue($element, 'showtotal', 'yes')));                         // on/1/yes/true = show (default), off/0/no/false = hide
        $chart->showTotal = in_array($showTotal, ['on', '1', 'yes', 'y', 'true']);
        $chart->totalLabel = (string)$this->LoadValue($element, 'totallabel', 'TOTAL', false, true);
        $chart->valueFormat = $this->LoadValue($element, 'valueformat|format|valuemask|mask', '', false);
        $font_element = $this->LoadValue($element, 'totalfont', []);
        if (count($font_element) > 0) {
            $chart->totalFont = $this->ProcessFont('', $font_element);      // Font of the total label
        }
        if ($chart->legend != null && $legendSettings->valueFormat == '') {
            // Legend values : same format of the total
            $legendSettings->valueFormat = $chart->valueFormat;
        }
        $chart->render($this);
	}

    // ***************************
	
    /**
     * Print a gauge chart
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with gauge chart settings (style, position, data value, ..)
     * @return void                         No return
     */
	private function ProcessGaugeChart($key, $element, $x_offset, $y_offset) : void
	{
		// Title font (optional, use default font if custom font is not set)
        $titleFont = $this->font;
		$font_element = $this->LoadValue($element, 'titlefont', []);
		if (count($font_element) > 0) {
			$titleFont = $this->ProcessFont('', $font_element);     // Title font
		}	
        
		// Gauge chart container, chart size (radius) and style
        $box = $this->processBoxSettings('ProcessGaugeChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $border = $this->LoadValue($element, 'border', 0);
        $radius = $this->LoadValue($element, 'r|radius', 0);                    // r=0 : Auto calculate chart radius to fill container area
		$style = strtoupper($this->LoadValue($element, 'style', 'DONUTS'));     // DONUTS = Ring style (default)
        $title = $this->LoadValue($element, 'title', '', false, true);

        // Chart data value
        $value = (float)$this->LoadValue($element, 'value', 0.0, true, true);                // Gauge value
        $minValue = $this->LoadValue($element, 'minvalue', 0.0, false, true);         // Gauge min value (optional, default 0)
        $maxValue = $this->LoadValue($element, 'maxvalue', 100.0, false, true);        // Gauge max value

        // Legend settings
        $legendSettings = new PDFLegendSettings(0, 0, 0, 0, 0, false);
        $legend_element = $this->LoadValue($element, 'legend', []);     // legend settings
		if (count($legend_element) > 0) {
			$legendSettings = $this->ProcessLegend('', $legend_element, $x_offset, $y_offset, $x1, $y1, $x2, $y2);
		}

        // Segments settings
        $segments = [];
        $segments_element = $this->LoadValue($element, 'segmentlist', []);
        if (is_array($segments_element) && count($segments_element) > 0)
        {
            foreach ($segments_element as $segment) {
                $label = $this->LoadValue($segment, 'label', '', false, true);
                $fillColor = $this->LoadValue($segment, 'fillcolor', $this->randomHexColor(), true);
                $startValue = $this->LoadValue($segment, 'startvalue', 0.0, false, true);
                $endValue = $this->LoadValue($segment, 'endvalue', 100.0, false, true);
                $fill = new PDFFillSettings('S', $fillColor);
                $font_segment = $this->LoadValue($segment, 'font', []);
                $font = $this->ProcessFont('', $font_segment, $this->font);
                $symbol = $this->LoadValue($segment, 'symbol', '', false);
                $segments[] = new PDFChartSegment($label, $startValue, $endValue, $fill, $font, $symbol);
            }
        } else {
            // No segments defined, use one single default segment
            $fill = new PDFFillSettings('S', '009999');
            $text = new PDFFontSettings('helvetica', 'B', 14, '006666'); 
            $segments[] = new PDFChartSegment('', $minValue, $maxValue, $fill, $text);
        }
        
        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

        // Chart data items
        //$dataItems = $this->LoadDataItems($element);

		// Render chart
        $chart = new PDFGaugeChart($x1, $y1, $x2, $y2, $title, $titleFont, $radius, $border, $style, $minValue, $maxValue, $value, $segments);
        $chart->valueFormat = $this->LoadValue($element, 'valueformat|format|valuemask|mask', '', false);
        $this->LoadAxisSettings($element, $chart);
        if ($legendSettings->isVisible) {
            // The legend lists the chart segments (without values)
            $legendSettings->isValueVisible = false;
            $chart->legend = new PDFGraphLegend($legendSettings, $chart->getLegendItems());
        }
        $chart->render($this);
	}

    // ***************************
	
    /**
     * Print a kpi chart
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with kpi chart settings (title, position, data value, ..)
     * @return void                         No return
     */
	private function ProcessKpiChart($key, $element, $x_offset, $y_offset) : void
	{
		// Title font (optional, use default font if custom font is not set)
        $titleFont = $this->font;
		$font_element = $this->LoadValue($element, 'titlefont', []);
		if (count($font_element) > 0) {
			$titleFont = $this->ProcessFont('', $font_element);
		}	
        
		// Kpi chart container, radius, title, ...
        $box = $this->processBoxSettings('ProcessKpiChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $border = $this->LoadValue($element, 'border', 0);
        $radius = $this->LoadValue($element, 'r|radius', 0);
		$title = $this->LoadValue($element, 'title', '', false, true);

        // Chart data value
        $value = (float)$this->LoadValue($element, 'value', 0.0, true, true);    // Kpi value
        
        // Segments settings (optional)
        $segments = [];
        $segments_element = $this->LoadValue($element, 'segmentlist', []);
        if (is_array($segments_element) && count($segments_element) > 0)
        {
            foreach ($segments_element as $segment) {
                $label = $this->LoadValue($segment, 'label', '', false, true);
                $fillColor = $this->LoadValue($segment, 'fillcolor', $this->randomHexColor(), true);
                $startValue = $this->LoadValue($segment, 'startvalue', 0.0, false, true);
                $endValue = $this->LoadValue($segment, 'endvalue', 100.0, false, true);
                $fill = new PDFFillSettings('S', $fillColor);
                $font_segment = $this->LoadValue($segment, 'font', []);
                $font = $this->ProcessFont('', $font_segment, $this->font);
                $symbol = $this->LoadValue($segment, 'symbol', '', false);
                $segments[] = new PDFChartSegment($label, $startValue, $endValue, $fill, $font, $symbol);
            }
        } 

        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

		// Render chart
        $chart = new PDFKpiChart($x1, $y1, $x2, $y2, $title, $titleFont, $radius, $border, $value, $segments);
        $chart->valueFormat = $this->LoadValue($element, 'valueformat|format|valuemask|mask', '', false);
        $chart->render($this);
	}

    // ***************************

    /**
     * Print a table (version 1.0.13): header row, data rows (from SetTableData, a <datalist> or static <rows>) and totals
     * row. When the rows do not fit in the page the table continues on new pages.
     *
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with table settings (position, columns, styles, data, ..)
     * @return void                         No return
     */
    private function ProcessTable($key, $element, $x_offset, $y_offset) : void
    {
        if ($this->tableRendering) {
            throw new \Exception('PDFReport.ProcessTable() : A table cannot be printed while another table is printed (eg. in its page_header or page_footer content)');
        }
        $sec = $this->GetCurrentSection();
        if ($sec != null && $sec->HasDataProvider() && $sec->page === null) {
            throw new \Exception('PDFReport.ProcessTable() : A table cannot be printed in the section [' . $sec->id . '] (section with data rows and without page element). Print it in a section without data provider, or in a section with a page element (one record per page)');
        }

        $id = strtolower(trim((string)$this->LoadValue($element, 'id', 'table')));

        // Font of the data rows (optional, use default font if not set)
        $font = $this->font;
        $font_element = $this->LoadValue($element, 'font', []);
        if (is_array($font_element) && count($font_element) > 0) {
            $font = $this->ProcessFont('', $font_element);
        }
        $table = new PDFTable($id, $font);

        // Position and size
        $table->x = (float)$this->LoadValue($element, 'x|x1', 0, true) + $x_offset;
        $table->yStart = (float)$this->LoadValue($element, 'y_start|y|y1', 0, true) + $y_offset;
        if ($this->ValueExists($element, 'width')) {
            $table->width = (float)$this->LoadValue($element, 'width', 0);
        } elseif ($this->ValueExists($element, 'x2')) {
            $table->width = (float)$this->LoadValue($element, 'x2', 0) + $x_offset - $table->x;
        }
        $table->yEnd = (float)$this->LoadValue($element, 'y_end', $this->pdf->getPageHeight() - 10);
        $table->yStartNext = (float)$this->LoadValue($element, 'y_start_next', $table->yStart);
        $table->rowHeight = (float)$this->LoadValue($element, 'row_height', 6.0);
        $table->rowsCount = (int)$this->LoadValue($element, 'rows_count', 0);
        $table->headerHeight = (float)$this->LoadValue($element, 'header_height', $table->rowHeight);
        $table->vertAlign = (string)$this->LoadValue($element, 'vertalign|textvertalign', 'M');

        // Header, empty table, truncated values, borders
        $table->showHeader = $this->IsTrueValue($this->LoadValue($element, 'show_header|showheader', 'yes'));
        $table->repeatHeader = $this->IsTrueValue($this->LoadValue($element, 'repeat_header|repeatheader', 'yes'));
        $table->emptyText = (string)$this->LoadValue($element, 'empty_text|emptytext', '', false, true);
        $ellipsis = (string)$this->LoadValue($element, 'ellipsis', '...');
        if (in_array(strtolower(trim($ellipsis)), ['no', 'off', '0', 'false', 'n'])) $ellipsis = '';
        elseif ($this->IsTrueValue($ellipsis)) $ellipsis = '...';
        $table->ellipsis = $ellipsis;
        $table->border = (string)$this->LoadValue($element, 'border', 'A');
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (is_array($linestyle_element) && count($linestyle_element) > 0) {
            $table->outerLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
            $table->innerLine = $table->outerLine;
        }
        $linestyle_element = $this->LoadValue($element, 'outerlinestyle', []);
        if (is_array($linestyle_element) && count($linestyle_element) > 0) {
            $table->outerLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
        }
        $linestyle_element = $this->LoadValue($element, 'innerlinestyle', []);
        if (is_array($linestyle_element) && count($linestyle_element) > 0) {
            $table->innerLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
        }

        // Fonts and backgrounds
        $font_element = $this->LoadValue($element, 'headerfont', []);
        if (is_array($font_element) && count($font_element) > 0) {
            $table->headerFont = $this->ProcessFont('', $font_element, $table->headerFont);
        }
        $font_element = $this->LoadValue($element, 'totalfont', []);
        if (is_array($font_element) && count($font_element) > 0) {
            $table->totalFont = $this->ProcessFont('', $font_element, $table->totalFont);
        }
        $table->fill = $this->LoadTableFill($element, 'fill|fillstyle');
        $table->altFill = $this->LoadTableFill($element, 'altfill');
        $table->headerFill = $this->LoadTableFill($element, 'headerfill');
        $table->totalFill = $this->LoadTableFill($element, 'totalfill');

        // Columns
        $columns_element = $this->LoadValue($element, 'columns', [], true);
        if (is_array($columns_element)) {
            foreach ($columns_element as $columnKey => $column_element) {
                if (explode('.', $columnKey)[0] == 'column' && is_array($column_element)) {
                    $table->columns[] = $this->ProcessTableColumn($column_element, $table->font);
                }
            }
        }

        // Conditional row styles
        foreach ($this->LoadAllNodes($element, 'rowstyle') as $style_element) {
            $table->rowStyles[] = $this->ProcessTableStyle($style_element);
        }

        // Totals row : <totals label="Total" height="7" align="L"> <font .../> <fill .../> </totals>
        $table->totalHeight = (float)$this->LoadValue($element, 'total_height', $table->rowHeight);
        $showTotals = 'auto';
        $totals_element = $this->LoadValue($element, 'totals', null);
        if (is_array($totals_element)) {
            $table->totalLabel = (string)$this->LoadValue($totals_element, 'label|text|value', '', false, true);
            $table->totalHeight = (float)$this->LoadValue($totals_element, 'height', $table->totalHeight);
            $table->totalAlign = (string)$this->LoadValue($totals_element, 'align|horizalign', 'L');
            $showTotals = strtolower(trim((string)$this->LoadValue($totals_element, 'show|visible', 'auto')));
            $font_element = $this->LoadValue($totals_element, 'font', []);
            if (is_array($font_element) && count($font_element) > 0) {
                $table->totalFont = $this->ProcessFont('', $font_element, $table->totalFont);
            }
            $table->totalFill = $this->LoadTableFill($totals_element, 'fill|fillstyle') ?? $table->totalFill;
        } elseif (is_string($totals_element)) {
            $table->totalLabel = (string)$this->ReplaceTags($totals_element);
        }
        if ($showTotals == 'auto') {
            // The totals row is printed when a column has an aggregate function or a total text
            foreach ($table->columns as $column) {
                if ($column->aggregate !== '' || $column->totalText !== '') $table->showTotals = true;
            }
        } else {
            $table->showTotals = $this->IsTrueValue($showTotals);
        }

        // Pages added by the table : page settings, contents printed at the end (page_footer) and at the beginning (page_header) of each page
        $page_node = $this->LoadNode($element, 'page', []);
        if (is_array($page_node) && count($page_node) > 0) {
            $page = $this->ProcessPage('', $page_node, false);
        } else {
            $page = ($sec != null && $sec->page != null) ? $sec->page : $this->page;
        }
        $pageHeader = strtolower(trim((string)$this->LoadValue($element, 'page_header', '')));
        $pageFooter = strtolower(trim((string)$this->LoadValue($element, 'page_footer', '')));
        foreach ([$pageHeader, $pageFooter] as $contentId) {
            if ($contentId !== '' && !array_key_exists($contentId, $this->contents)) {
                throw new \Exception('PDFReport.ProcessTable() : Missing XML content element [' . $contentId . '] (page_header / page_footer of the table [' . $id . '])');
            }
        }
        $info = [ 'y' => 0.0, 'y_end' => $table->yEnd, 'y_start_next' => $table->yStartNext,
                  'page' => $page, 'page_header' => $pageHeader, 'page_footer' => $pageFooter ];

        // Data rows : SetTableData, <datalist id="..."/> or static <rows><row field="value" .../></rows>
        $dtlist = null;
        if (array_key_exists($id, $this->tableData)) {
            $table->rows = $this->tableData[$id];
        } else {
            $datalist_element = $this->LoadValue($element, 'datalist', '');
            $datalistId = is_array($datalist_element) ? (string)$this->LoadValue($datalist_element, 'id', '') : (string)$datalist_element;
            $datalistId = trim($datalistId);
            if ($datalistId !== '') {
                if (!array_key_exists($datalistId, $this->datalist)) {
                    throw new \Exception('PDFReport.ProcessTable() : Datalist [' . $datalistId . '] not found, set it with SetDatalist (table [' . $id . '])');
                }
                $dtlist = $this->datalist[$datalistId];
                $dtlist->Reset();
                $dtlist->setQuery($this->ReplaceTags($dtlist->getQueryRaw()));      // Placeholders in the query, eg. invoice_id={inv.id}
                if ($dtlist->ExecuteQuery() > 0) {
                    while (!$dtlist->EndOfData()) {
                        $table->rows[] = $dtlist->row;
                        $dtlist->NextRecord();
                    }
                }
            } else {
                $rows_element = $this->LoadValue($element, 'rows', []);
                if (is_array($rows_element)) {
                    foreach ($rows_element as $row_element) {
                        if (!is_array($row_element)) continue;
                        $row = [];
                        foreach ($row_element as $fieldKey => $fieldValue) {
                            $row[explode('.', $fieldKey)[0]] = is_array($fieldValue) ? '' : (string)$this->ReplaceTags($fieldValue);
                        }
                        $table->rows[] = $row;
                    }
                }
            }
        }
        foreach ($table->rows as $row) {
            if (!is_array($row)) {
                throw new \Exception('PDFReport.ProcessTable() : Each data row of the table [' . $id . '] must be an associative array');
            }
        }

        // Callbacks : conditions, placeholders, current row, page break
        $table->evaluate = fn(string $condition): bool => $this->EvaluateCondition($condition);
        $table->replaceTags = fn(string $text): string => (string)$this->ReplaceTags($text);
        $table->onRow = function (?array $row, int $rowNumber) use ($id, $dtlist) {
            $this->tableRow = ($row === null) ? null : [ 'id' => $id, 'row' => $row + [ 'ROWNUM' => $rowNumber ] ];
            if ($dtlist != null) $dtlist->row = $row;                       // Placeholders {datalist_id.field}
        };
        $table->onPageBreak = function () use ($info) {
            $this->TablePageBreak($info);
        };

        // Print the table
        $this->tableRendering = true;
        try {
            $table->Render($this);
        } finally {
            $this->tableRendering = false;
            $this->tableRow = null;
            if ($dtlist != null) $dtlist->row = null;
        }

        // End position (for print_content after="id") and variables {id.Y_END}, {id.ROWCOUNT}, {id.TOTAL.field}
        $info['y'] = $table->yPrinted;
        $this->tables[$id] = $info;
        $this->SetVar($id . '.Y_END', round($table->yPrinted, 2));
        $this->SetVar($id . '.ROWCOUNT', count($table->rows));
        foreach ($table->columns as $column) {
            if ($column->aggregate !== '' && $column->field !== '') {
                $this->SetVar($id . '.TOTAL.' . $column->field, $column->GetAggregate() ?? '');
            }
        }
    }

    // ***************************

    /**
     * Reads a <column> element of a table (version 1.0.13)
     */
    private function ProcessTableColumn($element, PDFFontSettings $tableFont) : PDFTableColumn
    {
        $column = new PDFTableColumn();
        $column->field = strtolower(trim((string)$this->LoadValue($element, 'field|name', '')));
        $column->value = (string)$this->LoadValue($element, 'value', '');
        if ($column->field === '' && $column->value === '') {
            throw new \Exception('PDFReport.ProcessTableColumn() : Missing field (or value) attribute of a table column');
        }
        $column->title = (string)$this->LoadValue($element, 'title|header', '', false, true);
        $column->width = trim((string)$this->LoadValue($element, 'width', '*'));
        $column->align = (string)$this->LoadValue($element, 'align|horizalign|textalign', 'L');
        $column->headerAlign = (string)$this->LoadValue($element, 'headeralign', '');
        $column->format = (string)$this->LoadValue($element, 'valueformat|format|valuemask|mask', '');
        $aggregate = strtoupper(trim((string)$this->LoadValue($element, 'aggregate|total', '')));
        if ($aggregate == 'AVERAGE') $aggregate = 'AVG';
        if ($aggregate !== '' && !in_array($aggregate, PDFTableColumn::AGGREGATES)) {
            throw new \Exception('PDFReport.ProcessTableColumn() : Invalid aggregate [' . $aggregate . '] of the column [' . $column->field . '], use: ' . implode(', ', PDFTableColumn::AGGREGATES));
        }
        $column->aggregate = $aggregate;
        $column->totalFormat = (string)$this->LoadValue($element, 'totalformat', '');
        $column->totalText = (string)$this->LoadValue($element, 'totaltext', '');
        $textFitCode = strtoupper(trim((string)$this->LoadValue($element, 'textfit', '')));
        $column->textFit = ($textFitCode === '' || $textFitCode[0] === 'T') ? null : $this->NormalizeTextFit($textFitCode);
        $font_element = $this->LoadValue($element, 'font', []);
        if (is_array($font_element) && count($font_element) > 0) {
            $column->font = $this->ProcessFont('', $font_element, $tableFont);
        }
        $column->fill = $this->LoadTableFill($element, 'fill|fillstyle');
        foreach ($this->LoadAllNodes($element, 'style') as $style_element) {
            $column->styles[] = $this->ProcessTableStyle($style_element);
        }
        return $column;
    }

    // ***************************

    /**
     * Reads a conditional style of a table row (<rowstyle>) or cell (<style>) (version 1.0.13)
     */
    private function ProcessTableStyle($element) : PDFTableStyle
    {
        if (!is_array($element)) $element = [];
        $fontStyle = $this->LoadValue($element, 'fontstyle', null);
        return new PDFTableStyle((string)$this->LoadValue($element, 'when|condition|if', ''),
                                 (string)$this->LoadValue($element, 'color|fontcolor', '', false, true),
                                 (string)$this->LoadValue($element, 'fill|fillcolor|backcolor', '', false, true),
                                 ($fontStyle === null || is_array($fontStyle)) ? null : (string)$fontStyle,
                                 (float)$this->LoadValue($element, 'fontsize', 0));
    }

    // ***************************

    /**
     * Reads the background of a table element: a child element (eg. <altfill color="F5F5F5"/>, solid if type is not set) or
     * an attribute with the color (eg. altfill="F5F5F5"). Returns null when not set or type="N" (version 1.0.13)
     */
    private function LoadTableFill($element, string $nodeKey) : ?PDFFillSettings
    {
        $fill_element = $this->LoadValue($element, $nodeKey, null);
        if (is_array($fill_element)) {
            if (count($fill_element) == 0) return null;
            $type = strtoupper(trim((string)$this->LoadValue($fill_element, 'type', 'S')));
            if ($type == 'N' || $type == '') return null;
            $color1 = ltrim(trim((string)$this->LoadValue($fill_element, 'startcolor|color|color1', 'FFFFFF', false, true)), '#');
            $color2 = ltrim(trim((string)$this->LoadValue($fill_element, 'endcolor|color2', $color1, false, true)), '#');
            $orientation = strtolower((string)$this->LoadValue($fill_element, 'orientation', 'horizontal'));
            return new PDFFillSettings($type, $color1, $color2, str_starts_with($orientation, 'v'));
        }
        if (is_scalar($fill_element) && trim((string)$fill_element) !== '') {
            return new PDFFillSettings('S', ltrim(trim((string)$this->ReplaceTags((string)$fill_element)), '#'));
        }
        return null;
    }

    // ***************************

    /**
     * Ends the current page of a table and adds a new page: prints the page_footer content, adds the page, prints
     * the page_header content (version 1.0.13)
     */
    private function TablePageBreak(array $info) : void
    {
        if ($info['page_footer'] !== '') {
            $this->ProcessContent($info['page_footer']);
        }
        $this->PdfAddPage($info['page']);
        if ($info['page_header'] !== '') {
            $this->ProcessContent($info['page_header']);
        }
    }

    // ***************************

    /**
     * Position of a content printed after a table (version 1.0.13), <print_content after="t1" ...>
     *  position="relative" (default) : the y of the content are relative to the end of the table (+ gap). With height set, when
     *                                  the content does not fit above the y_end of the table, it is printed on a new page at y_start_next
     *  position="fixed" top="240"    : the y of the content are absolute. When the table ends below top, the content is printed on a new page
     * The next content after the same table is placed below this one (top + height).
     *
     * @return float                        Y offset to add to the content
     */
    private function PlaceContentAfterTable(string $tableId, $print_content) : float
    {
        if (!array_key_exists($tableId, $this->tables)) {
            throw new \Exception('PDFReport.ProcessContent() : The table [' . $tableId . '] of the after attribute has not been printed yet');
        }
        $info = $this->tables[$tableId];
        $height = (float)$this->LoadValue($print_content, 'height', 0);
        $position = strtolower(trim((string)$this->LoadValue($print_content, 'position', 'relative')));
        if (str_starts_with($position, 'f')) {
            // Fixed position
            if (!$this->ValueExists($print_content, 'top')) {
                throw new \Exception('PDFReport.ProcessContent() : Missing top attribute of the content printed after the table [' . $tableId . '] with position="fixed"');
            }
            $top = (float)$this->LoadValue($print_content, 'top', 0);
            if ($info['y'] > $top + PDFTable::EPSILON) {
                $this->TablePageBreak($info);
            }
            $this->tables[$tableId]['y'] = $top + $height;
            return 0.0;
        }
        // Relative position
        $top = $info['y'] + (float)$this->LoadValue($print_content, 'gap', 0);
        if ($height > 0 && $top + $height > $info['y_end'] + PDFTable::EPSILON) {
            $this->TablePageBreak($info);
            $top = $info['y_start_next'];
        }
        $this->tables[$tableId]['y'] = $top + $height;
        return $top;
    }

    // ***************************

    // true for the values on, 1, yes, y, true (case insensitive)
    private function IsTrueValue($value) : bool
    {
        return !is_array($value) && in_array(strtolower(trim((string)$value)), ['on', '1', 'yes', 'y', 'true']);
    }

    // ***************************
	
    private function randomHexColor() {
        // Genera tre valori casuali per R, G, B (da 0 a 255)
        $r = mt_rand(0, 255);
        $g = mt_rand(0, 255);
        $b = mt_rand(0, 255);

        // Converte ogni valore in formato esadecimale e lo formatta a due cifre
        $hexR = str_pad(dechex($r), 2, '0', STR_PAD_LEFT);
        $hexG = str_pad(dechex($g), 2, '0', STR_PAD_LEFT);
        $hexB = str_pad(dechex($b), 2, '0', STR_PAD_LEFT);

        // Concatena i valori esadecimali per ottenere il colore completo
        return $hexR . $hexG . $hexB;
    }

    // ***************************

    /**
     * Print a new single bar chart.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with chart settings (style, position, data items, ..)
     * @return void                         No return
     */
	private function ProcessSingleBarChart($key, $element, $x_offset, $y_offset) : void
	{
		// Title font (optional, use default font if custom font is not set)
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'titlefont', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);              // Title font
		}

        // Axis font (optional, use default font if custom font is not set)
		$axisFont = $this->font;
		$font_element = $this->LoadValue($element, 'axisfont', []);
		if (count($font_element) > 0) {
			$axisFont = $this->ProcessFont('', $font_element);          // Axis font
		}

		// Chart container, chart size and style (eg. orientation vertical or horizontal)
        $box = $this->processBoxSettings('ProcessSingleBarChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $minValue = $this->LoadValue($element, 'minvalue', 0, false, true);
        $maxValue = $this->LoadValue($element, 'maxvalue', 0, false, true);      // 0 = Autoscale to total data items value
        //$border = $this->LoadValue($element, 'border', 0);
        $orientation = strtoupper($this->LoadValue($element, 'orientation', 'horizontal'));     // h / horiz / horizontal, v / vert / vertical
        $isVertical = str_starts_with(strtolower($orientation), 'v');
        $title = $this->LoadValue($element, 'title', '', false, true);

        // Legend settings
        $legendSettings = new PDFLegendSettings(0, 0, 0, 0, 0, false);
        $legend_element = $this->LoadValue($element, 'legend', []);     // legend settings
		if (count($legend_element) > 0) {
			$legendSettings = $this->ProcessLegend('', $legend_element, $x_offset, $y_offset, $x1, $y1, $x2, $y2);
		}
        
        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

        // Chart data items
        $dataItems = $this->LoadDataItems($element);

		// SingleBarChart
		$chart = new PDFSingleBarChart($x1, $y1, $x2, $y2, $isVertical, $minValue, $maxValue, $title, $font, $legendSettings, $dataItems);
        $chart->axisFont = $axisFont;
        $linestyle_element = $this->LoadValue($element, 'axislinestyle', []);
        if (count($linestyle_element) > 0) {
            $chart->axisLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}
        $chart->ticksCount = (int)$this->LoadValue($element, 'tickscount', 5);
        $this->LoadAxisSettings($element, $chart);
        $chart->render($this);
	}

    // ***************************

    /**
     * Print a bar chart.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with chart settings (style, position, data items, ..)
     * @return void                         No return
     */
	private function ProcessBarChart($key, $element, $x_offset, $y_offset) : void
	{
		// Title font (optional, use default font if custom font is not set)
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'titlefont', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);              // Title font
		}

        // Axis font (optional, use default font if custom font is not set)
		$axisFont = $this->font;
		$font_element = $this->LoadValue($element, 'axisfont', []);
		if (count($font_element) > 0) {
			$axisFont = $this->ProcessFont('', $font_element);          // Axis font
		}

        // Axis line style : width, color, dash, ...
        $axisLine = $this->line;
        $linestyle_element = $this->LoadValue($element, 'axislinestyle', []);
        if (count($linestyle_element) > 0) {
            $axisLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}

        // Load the measures list
        $measures = $this->ProcessMeasures($key, $element);

		// Chart container, chart size and style (eg. orientation vertical or horizontal)
        $box = $this->processBoxSettings('ProcessBarChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $minValue = $this->LoadValue($element, 'minvalue', 0, false, true);
        $maxValue = $this->LoadValue($element, 'maxvalue', 0, false, true);          // 0 = Autoscale based on max values of data items
        //$border = $this->LoadValue($element, 'border', 0);
        $orientation = strtoupper($this->LoadValue($element, 'orientation', 'horizontal'));     // h / horiz / horizontal, v / vert / vertical
        $isVertical = str_starts_with(strtolower($orientation), 'v');
        $title = $this->LoadValue($element, 'title', '', false, true);
        $barSize = $this->LoadValue($element, 'barsize', 0);                    // 0 = Auto calculate bar size
		$barMargin = $this->LoadValue($element, 'barmargin', 1.0);              // 1.00 mm margin between bars
        $ticksCount = $this->LoadValue($element, 'tickscount', 5);              // Number of ticks on the axis with numeric values ​​(Y-axis if isVertical=true)
        $showValues = $this->LoadValue($element, 'showvalues', 'off');          // off/0/no = false,  on/1/yes = true
        $showValues = strtolower(trim($showValues));
        $showValuesOnDataPoint = ($showValues == 'on' || $showValues == '1' || $showValues == 'yes');

        // Legend settings
        $legendSettings = new PDFLegendSettings(0, 0, 0, 0, 0, false);
        $legend_element = $this->LoadValue($element, 'legend', []);     // legend settings
		if (count($legend_element) > 0) {
			$legendSettings = $this->ProcessLegend('', $legend_element, $x_offset, $y_offset, $x1, $y1, $x2, $y2);
		}
        
        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

        // Chart data items
        $dataItems = $this->LoadDataItems($element);

		// BarChart
		$chart = new PDFBarChart($x1, $y1, $x2, $y2, $isVertical, $minValue, $maxValue, $barSize, $barMargin, $title, $font, $measures, $legendSettings, $dataItems, $ticksCount);
        $chart->axisFont = $axisFont;
        $chart->axisLine = $axisLine;
        $chart->showValuesOnDataPoint = $showValuesOnDataPoint;
        $this->LoadAxisSettings($element, $chart);
        $chart->render($this);
	}

    // ***************************

    private function ProcessMeasures($key, $element)
    {
        // Load the measures list
        $measures = [];
        $measures_element = $this->LoadValue($element, 'measures', [], true);           // Measures [0..n-1] - Required at least one measure
        if (is_array($measures_element) && count($measures_element) > 0) {           
            foreach ($measures_element as $measure) {
                if (is_array($measure)) {
                    // Unique ID (optional)
                    $id = $this->LoadValue($measure, 'id|key', '');
                    // Measure Label (required)
                    $label = $this->LoadValue($measure, 'label', '', true, true);
                    // Measure value format mask or value format key for user defined callback format function
                    $valueFormat = $this->LoadValue($measure, 'valueformat|format|valuemask|mask', '', false);
                    // Measure Line style : width, color, dash, ...      
                    $line = $this->line;
                    $linestyle_element = $this->LoadValue($measure, 'linestyle', []);
                    if (count($linestyle_element) > 0) {
                        $line = $this->ProcessLineStyle('', $linestyle_element, false, false);
                    }
                    // Fill style and color/s
                    $fill = $this->fill;
                    $fill_element = $this->LoadValue($measure, 'fillstyle|fill', []);
                    if (count($fill_element) > 0) {
                        $fill = $this->ProcessFill('', $fill_element, false, false);
                    }
                    // Measure Symbol settings for data points
                    $symbol = null;
                    $symbol_element = $this->LoadValue($measure, 'symbolstyle', []);
                    if (count($symbol_element) > 0) {
                        $symbol = $this->ProcessSymbolStyle('', $symbol_element);
                    } 
                    // Add measure lo measures list
                    $measures[] = new PDFMeasure($id, $label, $valueFormat, $line, $fill, $symbol);
                }
            }
		}
        return $measures;
    }

    // ***************************

    /**
     * Print a line chart.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with chart settings (style, position, data items, ..)
     * @return void                         No return
     */
	private function ProcessLineChart($key, $element, $x_offset, $y_offset) : void
	{
		// Title font (optional, use default font if custom font is not set)
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'titlefont', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);              // Title font
		}

        // Axis font (optional, use default font if custom font is not set)
		$axisFont = $this->font;
		$font_element = $this->LoadValue($element, 'axisfont', []);
		if (count($font_element) > 0) {
			$axisFont = $this->ProcessFont('', $font_element);          // Axis font
		}

        // Axis line style : width, color, dash, ...
        $axisLine = $this->line;
        $linestyle_element = $this->LoadValue($element, 'axislinestyle', []);
        if (count($linestyle_element) > 0) {
            $axisLine = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}

        // Load the measures list
        $measures = $this->ProcessMeasures($key, $element);

		// Chart container, chart size and style (eg. orientation vertical or horizontal)
        $box = $this->processBoxSettings('ProcessLineChart', $element, 0, 0);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        $minValue = $this->LoadValue($element, 'minvalue', 0, false, true);
        $maxValue = $this->LoadValue($element, 'maxvalue', 0, false, true);          // 0 = Autoscale based on max values of data items
        //$border = $this->LoadValue($element, 'border', 0);
        $title = $this->LoadValue($element, 'title', '', false, true);
        $ticksCount = $this->LoadValue($element, 'tickscount', 5);      // Number of ticks on the axis with numeric values ​​(Y-axis if isVertical=true)
        $style = $this->LoadValue($element, 'style', 'L');              // L-Line (default), A-Area
        $chartStyle =  (strtoupper(substr(trim($style), 0, 1)) == 'A') ? ChartStyleType::Area : ChartStyleType::Line;
        $opacity = $this->LoadValue($element, 'opacity', 1.0);          // Range: 0..1
        if ($opacity < 0.0) $opacity = 0.0;
        if ($opacity > 1.0) $opacity = 1.0;

        // Legend settings
        $legendSettings = new PDFLegendSettings(0, 0, 0, 0, 0, false);
        $legend_element = $this->LoadValue($element, 'legend', []);     // legend settings
		if (count($legend_element) > 0) {
			$legendSettings = $this->ProcessLegend('', $legend_element, $x_offset, $y_offset, $x1, $y1, $x2, $y2);
		}
        
        // Adjust chart container position offset
        $x1 += $x_offset;
		$y1 += $y_offset;
		$x2 += $x_offset;
		$y2 += $y_offset;

        // Chart data items
        $dataItems = $this->LoadDataItems($element);

		// LineChart
		$chart = new PDFLineChart($x1, $y1, $x2, $y2, $minValue, $maxValue, $title, $font, $measures, $legendSettings, $dataItems, $ticksCount);
        $chart->axisFont = $axisFont;
        $chart->axisLine = $axisLine;
        $chart->style = $chartStyle;
        $chart->opacity = $opacity;
        $this->LoadAxisSettings($element, $chart);
        $chart->render($this);
	}

    // ***************************

    /**
     * Gets an array of PDFChartItem from a <datalist> node
     */
    private function LoadDataItems($element) 
    {
        // Chart data items
        $dataItems = [];
		$dataList = $this->LoadValue($element, 'datalist', []);
        $datalistId = $this->loadValue($dataList, 'id', '');
        if ($datalistId == '') {
            // No valid data source, use static values in XML code
            if (is_array($dataList) && count($dataList) > 0) {
                foreach ($dataList as $data) {
                    if (is_array($data)) {
                        $float_values = $this->ParseChartValues($this->LoadValue($data, 'value', ''));     // <data label=".."/> without value : missing value
                        $color = $this->LoadValue($data, 'color', $this->randomHexColor(), true);
                        $item = new PDFChartItem($this->LoadValue($data, 'label', '', true),
                                                    $float_values, 
                                                    0, 
                                                    new PDFFillSettings('S', $color));
                        $dataItems[] = $item;
                    }
                }
            }
        } else {
            // Dinamic datalist, load data values from db ()
            $dtlist = null;
            if (array_key_exists($datalistId, $this->datalist))
                $dtlist = $this->datalist[$datalistId]; 
            if ($dtlist != null && is_array($dataList) && count($dataList) > 0) {
                $data = $this->LoadValue($dataList, 'data', [], true);
                // It cycles through the possible values and replaces the {id.xxx} placeholders with data loaded from the database
                $dtlist->Reset();
                if ($dtlist->ExecuteQuery() > 0) {
                    while (!$dtlist->EndOfData()) {

                        $label = $this->LoadValue($data, 'label', '', true, true);      // label, value, color : replace placeholders {id.xxx} with data
                        $float_values = $this->ParseChartValues($this->LoadValue($data, 'value', '0', true, true));
                        $color = $this->LoadValue($data, 'color', $this->randomHexColor(), true, true);

                        $item = new PDFChartItem($label,
                                                    $float_values, 
                                                    0, 
                                                    new PDFFillSettings('S', $color));
                        $dataItems[] = $item;
                        $dtlist->NextRecord();
                    }
                }    
            }
        }		 
        if (count($dataItems) == 0) {
            // Error - No data set found
            throw new \Exception('PDFReport.LoadDataItems() : No data set found. Missing datalist or valid data tag.');
        }
        return $dataItems;
    }

    // ***************************

    /**
     * Loads the axis settings shared by the charts : axisformat (format mask of the numeric labels),
     * showaxis (on/off) and, for the gauge chart, the axisfont element (font of the min / max labels)
     */
    private function LoadAxisSettings($element, $chart) : void
    {
        $chart->axisFormat = (string)$this->LoadValue($element, 'axisformat', '', false);
        $showAxis = strtolower(trim((string)$this->LoadValue($element, 'showaxis', 'yes')));
        $chart->showAxis = in_array($showAxis, ['on', '1', 'yes', 'y', 'true']);
        if ($chart instanceof PDFGaugeChart) {
            $font_element = $this->LoadValue($element, 'axisfont', []);
            if (count($font_element) > 0) {
                $chart->axisFont = $this->ProcessFont('', $font_element);
            }
        }
    }

    // ***************************

    /**
     * Converts the values of a chart data element (one value for each measure, separated by a space) to an array of float.
     * An empty value (eg. an empty field: "{d.a} {d.b}" with d.b empty), "null", "-" or "n/a" is a missing value (null): 
     * the line chart does not draw its point. The value 0 is a valid value.
     */
    private function ParseChartValues($values) : array
    {
        $result = [];
        foreach (explode(' ', (string)$values) as $value) {
            $value = trim($value);
            $result[] = in_array(strtolower($value), [ '', 'null', '-', 'n/a' ], true) ? null : floatval($value);
        }
        return $result;
    }

    // ***************************
	
    /**
     * Print a new rectangle with rounded corners (optional), without text inside.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with rectangle settings (style, position, border, fill, ..)
     * @return void                         No return
     */
	private function ProcessRectangle($key, $element, $x_offset, $y_offset)
	{
		// Rectangle area
        $box = $this->processBoxSettings('ProcessRectangle', $element, $x_offset, $y_offset);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        // Border radius and style
        $r = (float)$this->LoadValue($element, 'r|radius', 0, false, true);      // Corner radius (not affected by position offset)
		$border = $this->LoadValue($element, 'border', '1111');                // 1=show border, 0=no border  (4 values : left, top, right, bottom)
		
        // Line style : width, color, dash, ...
        $line = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
            $line = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}
		
		// Fill style and color/s
		$fill = $this->fill;
		$fill_element = $this->LoadValue($element, 'fillstyle|fill', []);
        if (count($fill_element) > 0) {
            $fill = $this->ProcessFill('', $fill_element, false, false);
		}

		// Print rectangle
		$this->PdfRectangle($x1, $y1, $x2, $y2, $r, $border, $line, $fill);

	}

    // ***************************
	
    /**
     * Return the line style, optionally apply it to the PDF document and optionally set is as default.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with line settings (style)
     * @return PDFLineSettings              Line style settings object
     */
	private function ProcessLineStyle($key, $element, $applySettings = false, $setAsDefault = false) : PDFLineSettings
	{
		/*                    
		  Line style. Array with keys among the following:
			width (float): Width of the line in user units.
			cap (string): Type of cap to put on the line. Possible values are: butt, round, square. The difference between "square" and "butt" is that "square" projects a flat end past the end of the line.
			join (string): Type of join. Possible values are: miter, round, bevel.
			dash (mixed): Dash pattern. Is 0 (without dash) or string with series of length values, which are the lengths of the on and off dashes. For example: "2" represents 2 on, 2 off, 2 on, 2 off, ...; "2,1" is 2 on, 1 off, 2 on, 1 off, ...
			phase (integer): Modifier on the dash pattern which is used to shift the point at which the pattern starts.
			color (array): Draw color. Format: array(GREY) or array(R,G,B) or array(C,M,Y,K) or array(C,M,Y,K,SpotColorName).
		*/
        $lineSettings = new PDFLineSettings();
		$lineSettings->width = $this->LoadValue($element, 'linewidth|width', $this->line->width, false, true);
		$lineSettings->cap = $this->LoadValue($element, 'linecap|cap', $this->line->cap, false, true);
		$lineSettings->join = $this->LoadValue($element, 'linejoin|join', $this->line->join, false, true);
		$lineSettings->dash = $this->LoadValue($element, 'linedash|dash', $this->line->dash, false, true);
		$lineSettings->phase = $this->LoadValue($element, 'linephase|phase', $this->line->phase, false, true);
		$lineSettings->rgbColor = $this->LoadValue($element, 'linecolor|color', $this->line->rgbColor, false, true);       // RGB hex format, eg. FF0000 (red)
		if ($applySettings)
            $this->PdfSetLineStyle($lineSettings);
        if ($setAsDefault)
            $this->line = $lineSettings;
        return $lineSettings;
	}
	
    // ***************************
	
    /**
     * Return the line style, optionally apply it to the PDF document and optionally set is as default.
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with line settings (style)
     * @return PDFLineSettings              Line style settings object
     */
	private function ProcessSymbolStyle($key, $element) : PDFSymbolSettings
	{
		$shape = $this->LoadValue($element, 'shape', 'N');
		$size = $this->LoadValue($element, 'size|radius', 2.0);
		
        // Line style : width, color, dash (optional, use default line settings if not set)
        $line = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
			$line = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}

        // Fill style and color/s
		$fill = $this->fill;
		$fill_element = $this->LoadValue($element, 'fillstyle|fill', []);
        if (count($fill_element) > 0) {
            $fill = $this->ProcessFill('', $fill_element, false, false);
		}

        $symbolSettings = new PDFSymbolSettings($shape, $size, $line, $fill);
        return $symbolSettings;
	}

    // ***************************
	
    /**
     * Gets the legend settings
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with legend settings (...)
     * @return PDFLegendSettings            Return an object
     */
	private function ProcessLegend($key, $element, $x_offset, $y_offset, $defaultX1, $defaultY1, $defaultX2, $defaultY2) : PDFLegendSettings
	{
        // Legend area
        $box = $this->processBoxSettings('ProcessLegend', $element, $x_offset, $y_offset);
        $x1 = $box->x1;
        $y1 = $box->y1;
        $x2 = $box->x2;
        $y2 = $box->y2;

        // Other legend settings
        $position = strtoupper($this->LoadValue($element, 'position', 'BOTTOM'));           // Legend position : N/NONE, T/TOP, B/BOTTOM, R/RIGHT, L/LEFT
        $orientation = strtoupper($this->LoadValue($element, 'orientation', 'HORIZ'));      // H/HORIZ/HORIZONTAL, V/VERT/VERTICAL
        $isVertical = str_starts_with($orientation, 'V');
		$radius = $this->LoadValue($element, 'r|radius', 0);                                // Border radius of the legend background
        $visible = strtolower($this->LoadValue($element, 'visible|visibile', 'true'));      // 1,true,yes,on = legend is visible / 0,false,no,off = legend is hidden ("visibile" : old misspelled name, kept for compatibility)
        $isVisible = ($visible == '1' || $visible == 'true' || $visible == 'yes' || $visible == 'on');
        $opacity = $this->LoadValue($element, 'opacity', 1.0);                              // 0..1
        if ($opacity < 0.0) $opacity = 0.0;
        if ($opacity > 1.0) $opacity = 1.0;

        // Title text
        $title = $this->LoadValue($element, 'title', '', false);
        
        // Font for title and labels (optional, use default font if custom font if not set)
		$font = $this->font;
		$font_element = $this->LoadValue($element, 'font', []);
		if (count($font_element) > 0) {
			$font = $this->ProcessFont('', $font_element);
		}

        // Line style : width, color, dash (optional, use default line settings if not set)
        $line = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
			$line = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}

        // Fill style and color/s
		$fill = $this->fill;
		$fill_element = $this->LoadValue($element, 'fillstyle|fill', []);
        if (count($fill_element) > 0) {
            $fill = $this->ProcessFill('', $fill_element, false, false);
		}

        $settings = new PDFLegendSettings($x1, $y1, $x2, $y2, $radius, $isVisible, $opacity, $title, $font, $isVertical, $line, $fill);

        // Sizes of the legend elements (optional, mm)
        $settings->padding = (float)$this->LoadValue($element, 'padding', $settings->padding, false, true);
        $settings->marginBetweenItems = (float)$this->LoadValue($element, 'itemmargin', $settings->marginBetweenItems, false, true);
        $settings->boxSize = (float)$this->LoadValue($element, 'boxsize', $settings->boxSize, false, true);
        $settings->titleHeight = (float)$this->LoadValue($element, 'titleheight', $settings->titleHeight, false, true);
        $settings->itemLabelHeight = (float)$this->LoadValue($element, 'labelheight|itemheight', $settings->itemLabelHeight, false, true);
        // Values after the labels (pie and single bar charts) : showvalues on/off and format mask
        $showValues = strtolower(trim((string)$this->LoadValue($element, 'showvalues', 'yes')));
        $settings->isValueVisible = in_array($showValues, ['on', '1', 'yes', 'y', 'true']);
        $settings->valueFormat = (string)$this->LoadValue($element, 'valueformat|format', '', false);
        return $settings;
	}

	// ***************************
	
    /**
     * Set the current font style
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with font settings (family, style, size, color)
     * @param PDFFontSettings $defaultFont  Default font settings to use if font setting is missing 
     * @return PDFFontSettings              Return a PDFFontSettings object
     */
	private function ProcessFont($key, $element, $defaultFont = null) : PDFFontSettings
	{
        if ($defaultFont == null) {
            // Use default font settings
            $defaultFont = $this->font;
        }   
		$font = new PDFFontSettings($defaultFont->family, $defaultFont->style, $defaultFont->size, $defaultFont->rgbColor);
		$font->family = $this->LoadValue($element, 'fontfamily|family', $font->family, false, true);
		$font->style =  $this->LoadValue($element, 'fontstyle|style', $font->style, false, true);
		$font->size =  $this->LoadValue($element, 'fontsize|size', $font->size, false, true);
		$font->SetRGBColor($this->LoadValue($element, 'fontcolor|color', $font->rgbColor, false, true));       // RGB hex format
		return $font;
	}
	
	// ***************************
	
    /**
     * Print a new circle
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with circle settings (style, position, size)
     * @return void                         No return
     */
	private function ProcessCircle($key, $element, $x_offset, $y_offset)
	{
		$x = $this->LoadValue($element, 'x', 0, true) + $x_offset;
		$y = $this->LoadValue($element, 'y', 0, true) + $y_offset;
		$r  = $this->LoadValue($element, 'r', 0, true);
		if ($r <= 0) return;
        
		// Angle start-end
		$angstart = $this->LoadValue($element, 'angstart', 0.0, false);
		$angend  = $this->LoadValue($element, 'angend', 360.0, false);
		
        /*
        // Line style : width, color, dash, ...
        $lineUpdated = false;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
            $lineUpdated = true;
            $this->ProcessLineStyle('', $linestyle_element, $lineUpdated, false);
		}
        */
		// Line style : width, color, dash (optional, use default line settings if not set)
        $lineStyle = $this->line;
        $linestyle_element = $this->LoadValue($element, 'linestyle', []);
        if (count($linestyle_element) > 0) {
			$lineStyle = $this->ProcessLineStyle('', $linestyle_element, false, false);
		}

        // Fill style and color/s
		$fillStyle = $this->fill;
		$fill_element = $this->LoadValue($element, 'fillstyle|fill', []);
        if (count($fill_element) > 0) {
            $fillStyle = $this->ProcessFill('', $fill_element, false, false);
		}

		//$this->pdf->Circle($x, $y, $r, $angstart, $angend);
        $this->PdfCircle($x, $y, $r, $angstart, $angend, $lineStyle, $fillStyle);
		
        /*
		if ($lineUpdated) {
			// Restore default line settings
			$this->PdfSetLineStyle($this->line);
		}
        */
	}
	
	// ***************************
	
    /**
     * Print a new barcode
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with barcode settings (style, position, size)
     * @return void                         No return
     */
	private function ProcessBarcode($key, $element, $x_offset, $y_offset)
	{
        // Barcode area
        $box = $this->processBoxSettings('ProcessBarcode', $element, $x_offset, $y_offset);

        // Barcode settings: each barcode starts from the default settings (settings are not inherited from the previous barcode)
        $barcode = clone $this->barcode;

        $barcode->x = $box->x1;
		$barcode->y = $box->y1;
		$barcode->width = $box->width;
		$barcode->height = $box->height;

        // Other barcode settings
		$barcode->align = $this->LoadValue($element, 'align', $barcode->align);
		$barcode->type = $this->LoadValue($element, 'type', $barcode->type);
		$barcode->border = $this->LoadValue($element, 'border', $barcode->border);
		$barcode->rgbColor = ltrim($this->LoadValue($element, 'color|fgcolor', $barcode->rgbColor, false, true), '#');           // Bars / modules color (version 1.0.12)
		$barcode->rgbBackColor = ltrim($this->LoadValue($element, 'backcolor|bgcolor', $barcode->rgbBackColor, false, true), '#');  // Background color (version 1.0.12)
		$value = $this->LoadValue($element, 'value', $barcode->value, true, true);              // {id.xxx}
		$barcode->value = $value;
		if ($barcode->Is2D()) {
			// 2D barcode (QR code, DataMatrix, PDF417): square modules, the barcode keeps its proportions and is aligned in the print area
			$this->Print2DBarcode($barcode);
			return;
		}
		$this->pdf->write1DBarcode($barcode->value, $barcode->type,
								   $barcode->x, $barcode->y, $barcode->width, $barcode->height, $barcode->xres,
								   $barcode->GetStyle());
	}

	// ***************************

	/**
	 * Print a 2D barcode (QRCODE, QRCODE,L / M / Q / H, DATAMATRIX, PDF417) into the barcode print area
	 *
	 * @access private
	 * @param PDFBarcodeSettings $barcode   Barcode settings (print area, type, value, colors)
	 * @return void                         No return
	 */
	private function Print2DBarcode(PDFBarcodeSettings $barcode) : void
	{
		if ((string)$barcode->value === '') return;
		$width = $barcode->width;
		$height = $barcode->height;
		$x = $barcode->x;
		$y = $barcode->y;
		$type = strtoupper($barcode->type);
		if (str_starts_with($type, 'QRCODE') || $type == 'DATAMATRIX') {
			// Square barcode: the largest square in the print area, aligned horizontally (L, C, R) and centered vertically
			$size = min($width, $height);
			$align = strtoupper($barcode->align);
			if ($align == 'C') $x += ($width - $size) / 2;
			elseif ($align == 'R') $x += ($width - $size);
			$y += ($height - $size) / 2;
			$width = $size;
			$height = $size;
		}
		// TCPDF reduces a 2D barcode that goes over the right page margin: the position is set by the template, so the margin is ignored
		$margins = $this->pdf->getMargins();
		$this->pdf->setRightMargin(0);
		$this->pdf->write2DBarcode((string)$barcode->value, $barcode->type, $x, $y, $width, $height, $barcode->Get2DStyle(), 'N', false);
		$this->pdf->setRightMargin($margins['right']);
	}
	
	// ***************************
	
    /**
     * Print a new image (loaded from file)
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with image settings (style, position, size)
     * @return void                         No return
     */
	private function ProcessImage($key, $element, $x_offset, $y_offset)
	{
		// public Image(string $file[, float|null $x = null ][, float|null $y = null ][, float $w = 0 ][, float $h = 0 ][, string $type = '' ][, mixed $link = '' ][, string $align = '' ][, mixed $resize = false ][, int $dpi = 300 ][, string $palign = '' ][, bool $ismask = false ][, mixed $imgmask = false ][, mixed $border = 0 ][, mixed $fitbox = false ][, bool $hidden = false ][, bool $fitonpage = false ][, bool $alt = false ][, array<string|int, mixed> $altimgs = array() ]) : mixed|false

        // Image file
		$file = $this->LoadValue($element, 'file', '', true, true);
        if ($file == '') {
            throw new \Exception('PDFReport.ProcessImage() : Image file name missing');
        }

        // Image area
        $box = $this->processBoxSettings('ProcessImage', $element, $x_offset, $y_offset);
        $x = $box->x1;
        $y = $box->y1;
        $width = $box->width;
        $height = $box->height;

        // Other image settings
        $align = $this->LoadValue($element, 'align', '');
        $palign = $this->LoadValue($element, 'palign', '');
        $border = $this->LoadValue($element, 'border', '0');
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        switch ($ext) {
            case 'png':
            case 'gif':
            case 'jpg':
            case 'jpeg':    
            case 'bmp':
                $this->pdf->Image($file, $x, $y, $width, $height, '', '', $align, true);
                break;
            case 'svg':
                $this->pdf->ImageSVG($file, $x, $y, $width, $height, '', $align, $palign, $border, true);
                break;
            default:
                // Error : Unsupported image type
                throw new \Exception('PDFReport.ProcessImage() : Unsupported image format [' . $ext . ']');
                break;
        }
		
	}
	
	// ***************************
	
    /**
     * Set the current fill style
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with fill settings (style)
     * @return PDFFillSettings              Fill style settings object
     */
	private function ProcessFill($key, $element, $applySettings = false, $setAsDefault = false) : PDFFillSettings
	{
        /*                    
          Fill style
            type (string): Type of fill. Possible values are: S - Solid, G - Gradient, P - Pattern.
            rgbColor1 (sting): Start color of the fill. Format : #RRGGBB. Required for solid and gradient fills.
            rgbColor2 (string): End color of the fill. Format : #RRGGBB. Optional for solid fills, required for gradient fills.
        */
        
		$type = trim(strtoupper($this->LoadValue($element, 'type', $this->fill->type)));
		$rgbColor1 = $this->LoadValue($element, 'startcolor|color|color1', $this->fill->rgbColor1, true, true);         // startcolor. Required always. {id.xxx}
		$rgbColor2 = $this->LoadValue($element, 'endcolor|color2', $this->fill->rgbColor2, false, true);                // endcolor (for gradient) {id.xxx}
        $orientation = strtoupper($this->LoadValue($element, 'orientation', 'horizontal'));                             // h / horiz / horizontal, v / vert / vertical
        $isVertical = str_starts_with(strtolower($orientation), 'v');
		$fillSettings = new PDFFillSettings($type, $rgbColor1, $rgbColor2, $isVertical);
        if ($applySettings) {
            if ($fillSettings->type == 'S') {
                // Solid fill
                $rgb = $fillSettings->GetStartColor();
                $this->pdf->setFillColor($rgb[0], $rgb[1], $rgb[2]);
            }
        }
        if ($setAsDefault) {
            $this->fill = $fillSettings;
        }
        return $fillSettings;
	}
	
    // ***************************
	
    /**
     * Set a variable value by it's name (if exists, only when overwrite = 1, Y, Yes, T, True)
     * 
     * @access private
     * @param string $key			        Element key
     * @param string $element			    Associative array element with variable settings (name and value)
     * @return void                         No return
     */
	private function ProcessVar($key, $element)
	{
		$name = $this->LoadValue($element, 'name', '', true);                   // Name and value are required
		$value = $this->LoadValue($element, 'value', '', true);
        $overwrite = $this->LoadValue($element, 'overwrite', 'Yes', false);
        $true_values = ['1', 'y', 'yes', 't', 'true'];
        $overwriteAsBool = in_array(strtolower($overwrite), $true_values);
		$this->SetVar($name, $value, $overwriteAsBool);
	}

    // ***************************

    /**
     * Evaluates a conditional expression and returns true if the element should be rendered.
     *
     * Expression format: "{left}operator{right}" where operator is one of: = != > < >= <=
     * Tags are resolved before evaluation. Numeric values use numeric comparison, otherwise string comparison.
     * An empty expression always returns true (element rendered normally).
     *
     * @access private
     * @param string $condition     Expression string, eg. "{fat_rig.tipo}=1" or "{val}!={COSTANTE}"
     * @return bool                 true: render element, false: skip element
     */
    private function EvaluateCondition(string $condition): bool
    {
        if (trim($condition) === '') return true;
        $expr = trim($this->ReplaceTags($condition));
        // A side can be empty (version 1.0.12): {row.note}= is true when the field is empty, {row.flag}=1 is false when the flag is empty
        if (preg_match('/^(.*?)(!=|>=|<=|=|>|<)(.*)$/s', $expr, $m)) {
            $left  = trim($m[1]);
            $op    = $m[2];
            $right = trim($m[3]);
            if (is_numeric($left) && is_numeric($right)) {
                $l = (float)$left;
                $r = (float)$right;
                return match($op) {
                    '='  => $l == $r,  '!=' => $l != $r,
                    '>'  => $l >  $r,  '<'  => $l <  $r,
                    '>=' => $l >= $r,  '<=' => $l <= $r,
                    default => true,
                };
            }
            return match($op) {
                '='  => $left === $right,  '!=' => $left !== $right,
                '>'  => strcmp($left, $right) >  0,
                '<'  => strcmp($left, $right) <  0,
                '>=' => strcmp($left, $right) >= 0,
                '<=' => strcmp($left, $right) <= 0,
                default => true,
            };
        }
        return $expr !== '' && $expr !== '0' && strtolower($expr) !== 'false';
    }

    // ***************************

    private function PdfAddPage(?PDFPageSettings $page)
    {
        if (is_null($page)) return;
        $format = ($page->format == 'C') ? [ $page->width, $page->height ] : $page->format;     // Custom page size or standard format
        $this->pdf->AddPage($page->orientation, $format);
        $this->pageIndex++;
        $this->pageCount++;
    }

    // ***************************

    private function PdfSetLineStyle(PDFLineSettings $line)
    {
        $style = $line->GetStyle();
        $this->pdf->setLineStyle($style);
    }

    // ***************************

    public function PdfSetFont(PDFFontSettings $font)
    {
        // Font family : helvetica (helvetica/b/i/bi), times (times/b/i/bi), courier (courier/b/i/bi), symbol, zapfdingbats
        $this->pdf->SetFont($font->family, $font->style, $font->size);
        $rgb = $font->GetColor();
        $this->pdf->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
    }

    // ***************************

    public function PdfSetDefaultFont() 
    {
        // Restore current font settings
		$this->PdfSetFont($this->font);
    }

    // ***************************

    public function PdfLine(float $x1, float $y1, float $x2, float $y2, ?PDFLineSettings $line = null)
    {
		$lineUpdated = false;
		if ($line != null) {			
			$this->PdfSetLineStyle($line);
			$lineUpdated = true;
		}
		
        $this->pdf->Line($x1, $y1, $x2, $y2);
	
		if ($lineUpdated) {
			// Restore default line settings
			$this->PdfSetLineStyle($this->line);
		}
    }

    // ***************************

	public function PdfBox(float $x1, float $y1, float $x2, float $y2, string $text = '', ?PDFFontSettings $font = null, $horizalign = 'L', $vertalign = 'M', $border = 1, ?PDFLineSettings $line = null, ?PDFFillSettings $fill = null, float $rotateAngle = 0.0, TextFit $textFit = TextFit::Auto)
    {
        $this->pdf->setXY($x1, $y1);
        $width = abs($x2 - $x1);
        $height = abs($y2 - $y1);

		$lineUpdated = false;
		if ($line != null) {
			// Custom line settings (border line) for this box
			$this->PdfSetLineStyle($line);
			$lineUpdated = true;
		}
		$fontUpdated = false;
		if ($font != null) {
			// Custom font for this box
			$this->PdfSetFont($font);
			$fontUpdated = true;
		}
	
        $fitToCell = false;
        if ($textFit == TextFit::Auto || $textFit == TextFit::Truncate) { 
            // Auto : Truncate text, if truncate fails (empty string) scales down font if text is too large
            $max_rows = 1;
            $fullText = $text;
            while ($this->pdf->getStringHeight($width, $text) > ($max_rows * $height)) {
                $text = mb_substr($text, 0, -1);       // Removes one character at a time
                if (mb_strlen($text) == 0) {
                    // If the string is completely deleted is necessary to increasing the box size (height/width) or rescale the text to fit it into the box
                    if ($textFit == TextFit::Auto) {
                        // Restore full text, scales down font if text is too large 
                        $text = $fullText;
                        $fitToCell = true;
                    }
                    break;      
                }
            }
        } else if ($textFit == TextFit::Resize) {
            // Resize : Scales down font if text is too large
            $fitToCell = true;
        }
        $fontSizePt = $this->pdf->getFontSizePt();
        if ($fitToCell && $text !== '') {
            // TCPDF does not print a word wider than the box (eg. a single character in a very narrow box) and its fitcell option
            // only reduces the font to fit the height: the font is reduced so that the widest word fits the width of the box
            // (words separated by spaces; a non-breaking space joins two words)
            $paddings = $this->pdf->getCellPaddings();
            $availableWidth = $width - $paddings['L'] - $paddings['R'];
            $wordWidth = 0.0;
            foreach (preg_split('/[ \t\r\n]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $wordWidth = max($wordWidth, $this->pdf->GetStringWidth($word));
            }
            if ($availableWidth > 0 && $wordWidth > $availableWidth) {
                $this->pdf->setFontSize($fontSizePt * ($availableWidth / $wordWidth) * 0.98);
                $this->pdf->resetLastH();       // Line height of the reduced font (used by the vertical alignment)
            }
        }

		$horizalign = $this->NormalizeHorizontalTextAlignment($horizalign);		// Horizontal text alignment
		$vertalign = $this->NormalizeVerticalTextAlignment($vertalign);			// Vertical text aligment
		
        $fillCell = false;
        if ($fill != null) {
            switch ($fill->type) {
                case 'S':
                    // S -Solid fill
                    $fillCell = true;
                    $rgb = $fill->GetStartColor();
                    $this->pdf->setFillColor($rgb[0], $rgb[1], $rgb[2]);
                    break;
                case 'L':
				case 'G':
                    // L- Linear gradient
                    $this->pdf->LinearGradient($x1, $y1, $width, $height, $fill->GetStartColor(), $fill->GetEndColor(), $fill->GetDirectionArray($x1, $y1, $x2, $y2));
                    break;
                case 'R':
                    // R - Radial gradient
                    $this->pdf->RadialGradient($x1, $y1, $width, $height, $fill->GetStartColor(), $fill->GetEndColor());
                    break;
            }
            if ($rotateAngle != 0.0) {
                $this->pdf->StartTransform();
                $this->pdf->Rotate($rotateAngle, $x1, $y1);
            }
            $this->pdf->MultiCell($width, $height, $text, $border, $horizalign, $fillCell, 1, $x1, $y1, true, 0, false, true, $height, $vertalign, $fitToCell);
            if ($rotateAngle != 0.0) {
                $this->pdf->StopTransform();
            }
            // Reset fill color
            if ($fillCell) {
                $rgb = $this->fill->GetStartColor();
                $this->pdf->setFillColor($rgb[0], $rgb[1], $rgb[2]);               
            }
        } else {
            if ($rotateAngle != 0.0) {
                $this->pdf->StartTransform();
                $this->pdf->Rotate($rotateAngle, $x1, $y1);
            }
            $this->pdf->MultiCell($width, $height, $text, $border, $horizalign, $fillCell, 1, $x1, $y1, true, 0, false, true, $height, $vertalign, $fitToCell);
            if ($rotateAngle != 0.0) {
                $this->pdf->StopTransform();
            }
        } 

        /*
        $pdf->MultiCell(
            $width,       // 1. Width
            $height,      // 2. Height
            $text,        // 3. Text
            $border,      // 4. Border
            $horizalign,  // 5. Horizontal Alignment
            $fillCell,    // 6. Fill
            1,            // 7. Line break (1 = next line)
            $x1,          // 8. X Position
            $y1,          // 9. Y Position
            true,         // 10. Reset height
            0,            // 11. Stretch (character stretching)
            false,        // 12. Is HTML
            true,         // 13. Autopadding
            $height,      // 14. Max Height (Crucial for fitcell to work)
            $vertalign,   // 15. Vertical Alignment
            true          // 16. FITCELL: Scales down font if text is too large
        );
        */
        //$this->pdf->Cell($width, $height, $text, $border, 0, $horizalign, $fill);
		
		if ($lineUpdated) {
			// Restore default line settings
			$this->PdfSetLineStyle($this->line);
		}
		if ($fontUpdated) {
			// Restore current font settings
			$this->PdfSetFont($this->font);
		} else if ($this->pdf->getFontSizePt() != $fontSizePt) {
            // Restore the font size reduced to fit the text
            $this->pdf->setFontSize($fontSizePt);
        }
    }

    // ***************************

	public function PdfRectangle(float $x1, float $y1, float $x2, float $y2, float $r, string $border = '1111', ?PDFLineSettings $line = null, ?PDFFillSettings $fill = null)
    {
        $this->pdf->setXY($x1, $y1);
        $width = abs($x2 - $x1);
        $height = abs($y2 - $y1);

		$lineUpdated = false;
		if ($line != null) {
			// Custom line settings (border line) for this box
			$this->PdfSetLineStyle($line);
			$lineUpdated = true;
		}
			
        $rgb = [];
        $fillStyle = '';
        if ($line instanceof PDFLineSettings && $line->width > 0)
        {
            $fillStyle = 'D';   // D: Draw border
            $this->PdfSetLineStyle($line);
        }            
        if ($fill != null && $fill->type == 'S') {
            // S -Solid fill
            $rgb = $fill->GetStartColor();
            $fillStyle .= 'F';                  // D : draw border, F : fill with color
        } 

        $this->pdf->RoundedRect($x1, $y1, $width, $height, $r, $border, $fillStyle, [], $rgb);
        
        // Restore default setting
		if ($lineUpdated) {
			// Restore default line settings
			$this->PdfSetLineStyle($this->line);
		}
        if ($line instanceof PDFLineSettings && $line->width > 0)
        {
            $this->PdfSetLineStyle($this->line);
        }     
    }

    // ***************************

	public function PdfCircle(float $x1, float $y1, float $r, $angStart, $angEnd, ?PDFLineSettings $lineSettings = null, ?PDFFillSettings $fillSettings = null)
    {
        $this->pdf->setXY($x1, $y1);
        
        /*
		$lineUpdated = false;
		if ($line != null) {
			// Custom line settings (border line) for this circle
			$this->PdfSetLineStyle($line);
			$lineUpdated = true;
		}
        */
        $lineStyle = [];
        if ($lineSettings != null) {
			// Custom line settings (border line) for this circle
			$lineStyle = $lineSettings->GetStyle();
		}
			
        $rgb = [];
        $circleStyle = '';
        if ($lineSettings instanceof PDFLineSettings && $lineSettings->width > 0)
        {
            $circleStyle = 'D';                   // D: Draw border
            $this->PdfSetLineStyle($lineSettings);
        }            
        if ($fillSettings != null && $fillSettings->type == 'S') {
            // S -Solid fill
            $rgb = $fillSettings->GetStartColor();
            $circleStyle .= 'F';                  // D : draw border, F : fill with color
        } 

        $this->pdf->Circle($x1, $y1, $r, $angStart, $angEnd, $circleStyle, $lineStyle, $rgb);

        /*
        // Restore default setting
		if ($lineUpdated) {
			// Restore default line settings
			$this->PdfSetLineStyle($this->line);
		}
        if ($line instanceof PDFLineSettings && $line->width > 0)
        {
            $this->PdfSetLineStyle($this->line);
        } 
        */ 
    }

    // ***************************

    private function LoadAllContents($template)
    {
        $contents = [];
        $element = $this->LoadAllNodes($template, 'content');

        if (is_array($element) && array_is_list($element)) {
            foreach ($element as $content) {
                $id = strtolower($this->LoadValue($content, 'id'));
                if (strlen($id) > 0)
                    $contents[$id] = $content;
            }
        } 

        return $contents;
    }

    // ***************************

    private function LoadNode($template, $nodeKey, $default = null)
    {
        foreach ($template as $key => $element) {
            $subKey = explode('.', $key)[0];
            if ($subKey == strtolower($nodeKey)) {
                return $element;
            }
        }
		if ($default != null || is_array($default)) return $default;
        if (!array_key_exists($nodeKey, $template)) {
            // Error : The node is missing
            throw new \Exception('PDFReport.LoadNode() : Missing XML node element [' . $nodeKey . ']');
        }
    }

    // ***************************

    private function LoadAllNodes($template, $nodeKey)
    {
        $nodes = [];
        foreach ($template as $key => $element) {
            $subKey = explode('.', $key)[0];
            if ($subKey == $nodeKey) {
                $nodes[] = $element;
            }
        }
        return $nodes;
    }

    // ***************************

    private function ValueExists($template, $nodeKey)
    {
        if (is_array($template)) {
            foreach ($template as $key => $element) {
                $subKey = explode('.', $key)[0];
				$nodeKeys = explode('|', $nodeKey);
				for ($t = 0; $t < count($nodeKeys); $t++) {
					if ($subKey == $nodeKeys[$t]) {
						return true;
					}
				}
            }
        } 
        return false;
    }

    // ***************************

	/**
	 * $nodeKey		eg. "color", "width|linewidth", ..
	 */
    private function LoadValue($template, $nodeKey, $default = '', $required = false, $doReplaceTags = false)
    {
        if (!is_array($template) && is_scalar($template) && (string)$template !== '' && in_array('value', explode('|', $nodeKey))) {
            // Element with a single value, eg. <opacity>0.5</opacity> or <opacity value="0.5" /> (both are converted to the string "0.5")
            return $doReplaceTags ? $this->ReplaceTags($template) : $template;
        }
        if (is_array($template)) {
            foreach ($template as $key => $element) {
                $subKey = explode('.', $key)[0];
				$nodeKeys = explode('|', $nodeKey);
				for ($t = 0; $t < count($nodeKeys); $t++) {
					if ($subKey == $nodeKeys[$t]) {
						if (is_array($element) && count($element) == 0)
							// Empty value, return default
							return $default;
						else {
                            // Found target element
                            if ($doReplaceTags)
                                return $this->ReplaceTags($element);
                            else
                                return $element;
                        }
					}
				}
            }
        } 
        if ($required && empty($default)) {
            // Error : The node is missing
            throw new \Exception('PDFReport.LoadValue() : Missing XML node element [' . $nodeKey . ']');
        }
        return $default;
    }
	
	// ***************************
	
	private function NormalizeHorizontalTextAlignment(string $align): string 
	{
		$alignMap = [
			'r' => 'R',
			'right' => 'R',
			
			'c' => 'C',
			'center' => 'C',
			'm' => 'C',
			'mid' => 'C',
			'middle' => 'C',
			
			'j' => 'J',
			'justification' => 'J',
			'justify' => 'J',
			
			'l' => 'L',
			'left' => 'L',
		];
		return $alignMap[strtolower(trim($align))] ?? 'L';
	}

	// ***************************
	
	private function NormalizeVerticalTextAlignment(string $align): string 
	{
		$alignMap = [
			't' => 'T',
			'top' => 'T',
			
			'm' => 'M',
			'mid' => 'M',
			'middle' => 'M',
            'c' => 'M',
			'cen' => 'M',
			'center' => 'M',
			
			'b' => 'B',
			'bot' => 'B',
			'bottom' => 'B'
		];
		return $alignMap[strtolower(trim($align))] ?? 'T';
	}
	
    // ***************************

    public function SetOpacity(float $opacity, $applySettings = true, $setAsDefault = false)
    {
        // Check for valid range
        if ($opacity < 0.0) $opacity = 0.0;
        if ($opacity > 1.0) $opacity = 1.0;
        // Set as default
        if ($setAsDefault) {
            $this->opacity = $opacity;
        }
        // Apply setting
        if ($applySettings) {
            $this->pdf->setAlpha($opacity);
        }
    }

    // ***************************

    public function GetOpacity() : float
    {
        return $this->opacity;
    }

    // ***************************

    public function ResetOpacity()
    {
        $this->pdf->setAlpha($this->opacity);
    }

    // ***************************

    /**
     * Adjusts the brightness of a color.
     *
     * @param string $hex The color in hexadecimal format (e.g., "ffcc00").
     * @param int $amount The amount to add or subtract (from -255 to 255).
     * Positive values make the color lighter, negative values make it darker.
     * @return string The new color in hexadecimal format.
     */
    public function adjustBrightnessColor($hex, $amount) {
        // Remove the leading '#' if present
        $hex = str_replace('#', '', $hex);

        // Check for a 3-digit hex code and expand it to 6 digits
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        // Extract the RGB values
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        // Add the amount to each RGB channel and clamp the values between 0 and 255
        $r = max(0, min(255, $r + $amount));
        $g = max(0, min(255, $g + $amount));
        $b = max(0, min(255, $b + $amount));

        // Convert the RGB values back to hexadecimal and format them
        return str_pad(dechex($r), 2, '0', STR_PAD_LEFT)
             . str_pad(dechex($g), 2, '0', STR_PAD_LEFT)
             . str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
    }

    // ***************************

    private function processBoxSettings($functionSourceName, $element, float $x_offset = 0.0, float $y_offset = 0.0) {
        // Gets the print area of element
        $x1 = $this->LoadValue($element, 'x|x1', 0, true) + $x_offset;
		$y1 = $this->LoadValue($element, 'y|y1', 0, true) + $y_offset;
        if ($this->ValueExists($element, 'width') && $this->ValueExists($element, 'height')) {
            $width = $this->LoadValue($element, 'width', 0);
		    $height = $this->LoadValue($element, 'height', 0);
            $x2 = $x1 + $width;
            $y2 = $y1 + $height;
        } else if (($this->ValueExists($element, 'x2') && $this->ValueExists($element, 'y2'))) {
            $x2 = $this->LoadValue($element, 'x2', $x1 + 30) + $x_offset;
		    $y2 = $this->LoadValue($element, 'y2', $y1 + 10) + $y_offset;
            $width = $x2 - $x1;
            $height = $y2 - $y1;
        } else {
            // Error - missing required argument 
            throw new \Exception('PDFReport.' . $functionSourceName . '() : Missing required arguments [width,height or x2,y2]');
        }

        $textFit = $this->textFit;                                   // If not set, use default settings 
        $textFitCode = $this->LoadValue($element, 'textfit', '');
        if ($textFitCode != '') {
            // Use custom text fit setting
            $textFit = $this->NormalizeTextFit($textFitCode);
        }
        $box = new PDFBoxSettings($x1, $y1, $x2, $y2, $textFit);
        return $box;
    }

    // ***************************
	
	private function NormalizeTextFit(string $textFitCode): TextFit
	{
        $textFit = TextFit::Auto;   // Default
        $textFitCode = trim(strtoupper($textFitCode));
		$fitCode = $textFitCode[0] ?? '';
        switch ($fitCode) {
            case 'N':
                $textFit = TextFit::None;
                break;
            case 'A':
                $textFit = TextFit::Auto;
                break;
            case 'T':
                $textFit = TextFit::Truncate;
                break;
            case 'R':
                $textFit = TextFit::Resize;
                break;
        }
		return $textFit;
	}
}

