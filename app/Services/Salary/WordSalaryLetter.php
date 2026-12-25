<?php

namespace App\Services\Salary;

use App\Models\ConsultantCategory;
use App\Services\LetterLogo;
use App\Services\LetterWatermark;
use App\Services\SignaturePicture;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Shared\XMLWriter;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * A Word offer letter with its tables in it: the salary breakup where its ${salary_breakup} placeholder stands, or on a
 * page of its own at the end; the full Annexure A, the place to sign and a consultant letter's table of categories where a
 * letter has their placeholders. The company's logo stands where ${company_logo} is, or at the top of the first page; the
 * watermark is a picture behind the words of every page, put into each header (a letter without one gets one).
 */
class WordSalaryLetter extends TemplateProcessor
{
    public const string TITLE = 'Annexure A: Salary breakup';

    private const string PAGE_BREAK = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

    private const array NO_BORDERS = ['borderSize' => 0, 'borderTopStyle' => 'none', 'borderLeftStyle' => 'none', 'borderRightStyle' => 'none', 'borderBottomStyle' => 'none'];

    private const array TABLE_STYLE = ['borderSize' => 4, 'borderColor' => 'D1D5DB', 'cellMarginLeft' => 80, 'cellMarginRight' => 80, 'cellMarginTop' => 40, 'cellMarginBottom' => 40];

    /** The name the watermark's picture has in a letter; WordToPdfConverter looks for it. */
    public const string WATERMARK_NAME = 'RMS watermark';

    private const string WATERMARK_FILE = 'media/rms-watermark.png';

    private const string RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** A4 in twentieths of a point, for a letter that does not say its page size. */
    private const array A4 = [11906, 16838];

    /**
     * A part of the letter, its list of relationships with a closing tag. Some programs write an empty list as
     * `<Relationships/>`; PhpWord and addWatermark() add pictures before `</Relationships>`, so the file broke or the
     * picture was lost.
     *
     * @param  string  $fileName
     * @return string
     */
    protected function readPartWithRels($fileName)
    {
        $part = parent::readPartWithRels($fileName);

        if (isset($this->tempDocumentRelations[$fileName])) {
            $this->tempDocumentRelations[$fileName] = (string) preg_replace('/<Relationships\b([^>]*?)\s*\/>/', '<Relationships$1></Relationships>', $this->tempDocumentRelations[$fileName], 1);
        }

        return $part;
    }

    /**
     * Puts the logo where the placeholder is, or at the top of the first page when the letter has no place for it. With
     * no logo the placeholder is left empty.
     */
    public function putLogo(string $placeholder, ?string $path): void
    {
        if ($path === null) {
            $this->setValue($placeholder, '');

            return;
        }

        if (! in_array($placeholder, $this->getVariables(), true)) {
            $this->tempDocumentMainPart = (string) preg_replace('/<w:body\b[^>]*>/', '$0<w:p><w:r><w:t>${'.$placeholder.'}</w:t></w:r></w:p>', $this->tempDocumentMainPart, 1);
        }

        [$width, $height] = LetterLogo::sizeInLetter($path);
        $this->setImageValue($placeholder, ['path' => $path, 'width' => $width, 'height' => $height, 'ratio' => false]);
        $this->declarePictures();
    }

    /**
     * Puts the watermark behind every page: into each header, and into a header of its own for pages that have none.
     *
     * @param  string  $text  the words of the watermark (LetterWatermark::text())
     */
    public function addWatermark(string $text): void
    {
        [$width, $height] = $this->pageSize();
        $this->zipClass->addFromString('word/'.self::WATERMARK_FILE, LetterWatermark::picture($text, $width / 20, $height / 20));
        $this->tempDocumentContentTypes = str_replace('</Types>', '<Override PartName="/word/'.self::WATERMARK_FILE.'" ContentType="image/png"/></Types>', $this->tempDocumentContentTypes);
        $this->declarePictures();
        $this->giveTheFirstPagesAHeader();

        foreach (array_keys($this->tempDocumentHeaders) as $index) {
            $part = $this->getHeaderName($index);
            $relation = 'rId'.$this->getNextRelationsIndex($part);
            $relations = $this->tempDocumentRelations[$part] ?? '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';
            $this->tempDocumentRelations[$part] = str_replace('</Relationships>', '<Relationship Id="'.$relation.'" Type="'.self::RELATIONSHIPS.'/image" Target="'.self::WATERMARK_FILE.'"/></Relationships>', $relations);
            $this->tempDocumentHeaders[$index] = (string) preg_replace('/<w:hdr\b[^>]*>/', '$0'.self::watermark($relation, $text, $width, $height, 9000 + $index), $this->tempDocumentHeaders[$index], 1);
        }
    }

    /**
     * Every PNG in the letter is declared as a picture too, as Word's checker wants, not only one by one.
     */
    private function declarePictures(): void
    {
        if (! preg_match('/<Default\b[^>]*Extension="png"/i', $this->tempDocumentContentTypes)) {
            $this->tempDocumentContentTypes = (string) preg_replace('/<Types\b[^>]*>/', '$0<Default Extension="png" ContentType="image/png"/>', $this->tempDocumentContentTypes, 1);
        }
    }

    /**
     * The page of the letter's first section, in twentieths of a point.
     *
     * @return array{int, int} width and height
     */
    private function pageSize(): array
    {
        preg_match('/<w:pgSz\b[^>]*>/', $this->tempDocumentMainPart, $size);
        $side = fn (string $name, int $usual): int => preg_match('/w:'.$name.'="(\d+)"/', $size[0] ?? '', $found) ? (int) $found[1] : $usual;

        return [$side('w', self::A4[0]), $side('h', self::A4[1])];
    }

    /**
     * A letter's first section without a header of its own (on every page, on the first page or on even pages, as the
     * letter is set up) gets an empty one, so the watermark has a place there too. Later sections without one show the
     * header before them.
     */
    private function giveTheFirstPagesAHeader(): void
    {
        if (! preg_match('/<w:sectPr\b[^>]*?(\/?)>/', $this->tempDocumentMainPart, $opening, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $isEmpty = $opening[1][0] === '/';
        $end = $isEmpty ? $opening[0][1] + strlen($opening[0][0]) : (int) strpos($this->tempDocumentMainPart, '</w:sectPr>', $opening[0][1]);
        $section = substr($this->tempDocumentMainPart, $opening[0][1], $end - $opening[0][1]);
        $kinds = array_filter([
            'default' => true,
            'first' => (bool) preg_match('/<w:titlePg(?![^>]*w:val="(?:0|false)")[^>]*\/>/', $section),
            'even' => (bool) preg_match('/<w:evenAndOddHeaders(?![^>]*w:val="(?:0|false)")[^>]*\/>/', (string) $this->tempDocumentSettingsPart),
        ]);
        $missing = array_filter(array_keys($kinds), fn (string $kind): bool => ! preg_match('/<w:headerReference\b[^>]*w:type="'.$kind.'"/', $section));

        if ($missing === []) {
            return;
        }

        $index = ($this->tempDocumentHeaders === [] ? 0 : max(array_keys($this->tempDocumentHeaders))) + 1;
        $main = $this->getMainPartName();
        $relation = 'rId'.$this->getNextRelationsIndex($main);
        $this->tempDocumentHeaders[$index] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="'.self::RELATIONSHIPS.'"></w:hdr>';
        $this->tempDocumentRelations[$main] = str_replace('</Relationships>', '<Relationship Id="'.$relation.'" Type="'.self::RELATIONSHIPS.'/header" Target="header'.$index.'.xml"/></Relationships>', (string) ($this->tempDocumentRelations[$main] ?? ''));
        $this->tempDocumentContentTypes = str_replace('</Types>', '<Override PartName="/word/header'.$index.'.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/></Types>', $this->tempDocumentContentTypes);

        $references = implode('', array_map(fn (string $kind): string => '<w:headerReference w:type="'.$kind.'" r:id="'.$relation.'" xmlns:r="'.self::RELATIONSHIPS.'"/>', $missing));
        $this->tempDocumentMainPart = $isEmpty
            ? substr_replace($this->tempDocumentMainPart, '<w:sectPr>'.$references.'</w:sectPr>', $opening[0][1], strlen($opening[0][0]))
            : substr_replace($this->tempDocumentMainPart, $references, $opening[0][1] + strlen($opening[0][0]), 0);
    }

    /**
     * The picture of the watermark, the size of the page and on it, behind the words, in a paragraph too small to move
     * anything in the header.
     */
    private static function watermark(string $relation, string $text, int $width, int $height, int $id): string
    {
        [$wide, $high] = [$width * 635, $height * 635];
        $about = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES);
        $name = self::WATERMARK_NAME;

        return '<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/><w:rPr><w:sz w:val="2"/></w:rPr></w:pPr>'
            .'<w:r><w:rPr><w:noProof/><w:sz w:val="2"/></w:rPr>'
            .'<w:drawing xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:r="'.self::RELATIONSHIPS.'">'
            .'<wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="0" behindDoc="1" locked="1" layoutInCell="0" allowOverlap="1">'
            .'<wp:simplePos x="0" y="0"/>'
            .'<wp:positionH relativeFrom="page"><wp:posOffset>0</wp:posOffset></wp:positionH>'
            .'<wp:positionV relativeFrom="page"><wp:posOffset>0</wp:posOffset></wp:positionV>'
            ."<wp:extent cx=\"{$wide}\" cy=\"{$high}\"/>"
            .'<wp:effectExtent l="0" t="0" r="0" b="0"/><wp:wrapNone/>'
            ."<wp:docPr id=\"{$id}\" name=\"{$name}\" descr=\"{$about}\"/>"
            .'<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
            ."<pic:nvPicPr><pic:cNvPr id=\"{$id}\" name=\"rms-watermark.png\"/><pic:cNvPicPr/></pic:nvPicPr>"
            ."<pic:blipFill><a:blip r:embed=\"{$relation}\"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>"
            ."<pic:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"{$wide}\" cy=\"{$high}\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></pic:spPr>"
            .'</pic:pic></a:graphicData></a:graphic></wp:anchor></w:drawing></w:r></w:p>';
    }

    /**
     * Puts the table where the placeholder is. Word wants a paragraph after a table, also in a cell.
     */
    public function putBreakup(string $placeholder, SalaryBreakup $breakup): void
    {
        $this->putXml($placeholder, $this->xml($this->table($breakup)).'<w:p/>');
    }

    /**
     * Puts the whole Annexure A where the placeholder is, starting on a new page.
     */
    public function putAnnexure(string $placeholder, SalaryAnnexure $annexure): void
    {
        $this->putXml($placeholder, self::PAGE_BREAK
            .$this->xml(new Text(SalaryAnnexure::TITLE, ['bold' => true, 'size' => 14], ['alignment' => 'center']))
            .$this->xml(new Text(implode('   |   ', $annexure->about), ['size' => 10]))
            .$this->xml($this->annexureTable($annexure))
            .'<w:p/>'
            .$this->notes($annexure->notes));
    }

    /**
     * Puts the table of every category, with its target, where the placeholder is.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $rows  as ConsultantCategory::letterRows() gives them
     */
    public function putCategories(string $placeholder, array $rows): void
    {
        $this->putXml($placeholder, $this->xml($this->categoriesTable($rows)).'<w:p/>');
    }

    /**
     * Puts the place for both sides to sign where the placeholder is.
     *
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>  $rows
     */
    public function putSignatures(string $placeholder, array $rows): void
    {
        $this->putXml($placeholder, $this->signatures($rows));
        $this->putPictures($rows);
    }

    /**
     * Adds the signatures after everything in the letter, for a letter without a place for them.
     *
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>  $rows
     */
    public function addSignatures(array $rows): void
    {
        $this->addAtEnd('<w:p/>'.$this->signatures($rows));
        $this->putPictures($rows);
    }

    /**
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, mark?: string, fields: array<string, string>}>>  $rows
     */
    private function signatures(array $rows): string
    {
        $xml = '';
        $columns = max(2, count($rows[0]));

        foreach ($rows as $row => $people) {
            $table = new Table(['cellMarginRight' => 120, ...self::NO_BORDERS]);
            $table->addRow(null, ['cantSplit' => true]);

            foreach ($people as $column => $side) {
                $cell = $table->addCell(intdiv(9200, $columns), ['valign' => 'top', ...self::NO_BORDERS]);
                $cell->addText($side['title'], ['bold' => true]);
                // A picture, or what stands for one that comes later (the candidate's signature), or the space to sign by hand.
                $later = $side['mark'] ?? null;
                $cell->addText($side['picture'] !== null ? '${'.self::pictureTag($row, $column).'}' : ($later ?? ''), [], ['spaceBefore' => $side['picture'] !== null || $later !== null ? 120 : 480, 'spaceAfter' => 0]);
                $cell->addText(str_repeat('_', $columns > 2 ? 22 : 30));
                $cell->addText($side['line'], ['bold' => true]);

                foreach ($side['fields'] as $label => $value) {
                    $cell->addText("{$label}: {$value}");
                }
            }

            $xml .= $this->xml($table).'<w:p/>';
        }

        return $xml;
    }

    /**
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>  $rows
     */
    private function putPictures(array $rows): void
    {
        foreach ($rows as $row => $people) {
            foreach ($people as $column => $side) {
                if ($side['picture'] !== null) {
                    [$width, $height] = SignaturePicture::sizeInLetter($side['picture']);
                    $this->setImageValue(self::pictureTag($row, $column), ['path' => $side['picture'], 'width' => $width, 'height' => $height, 'ratio' => false]);
                }
            }
        }
    }

    /**
     * A picture of this size, in pixels, where the placeholder is.
     */
    public function putPicture(string $placeholder, string $path, int $width, int $height): void
    {
        if (in_array($placeholder, $this->getVariables(), true)) {
            $this->setImageValue($placeholder, ['path' => $path, 'width' => $width, 'height' => $height, 'ratio' => false]);
            $this->declarePictures();
        }
    }

    /**
     * A paragraph holding only the placeholder, after everything in the letter, to be filled later.
     */
    public function addPlaceholderAtEnd(string $placeholder): void
    {
        $this->addAtEnd('<w:p><w:r><w:t>${'.$placeholder.'}</w:t></w:r></w:p>');
    }

    private static function pictureTag(int $row, int $column): string
    {
        return "signature_picture_{$row}_{$column}";
    }

    private function putXml(string $placeholder, string $xml): void
    {
        while (in_array($placeholder, $this->getVariables(), true) && $this->findContainingXmlBlockForMacro($placeholder) !== false) {
            $this->replaceXmlBlock($placeholder, $xml);
        }

        // Left over in a header or footer, where a table has no place.
        $this->setValue($placeholder, '');
    }

    /**
     * Adds the table on a page of its own, after everything in the letter.
     */
    public function addBreakupPage(SalaryBreakup $breakup): void
    {
        $this->addAtEnd(self::PAGE_BREAK
            .$this->xml(new Text(self::TITLE, ['bold' => true, 'size' => 13]))
            .'<w:p/>'
            .$this->xml($this->table($breakup))
            .'<w:p/>'
            .$this->notes(SalaryBreakupLines::notes($breakup)));
    }

    private function addAtEnd(string $xml): void
    {
        // The page set-up of the last section closes the body; everything goes before it.
        $end = strrpos($this->tempDocumentMainPart, '<w:sectPr');
        $end = $end !== false && ! str_contains(substr($this->tempDocumentMainPart, $end), '</w:p>') ? $end : strrpos($this->tempDocumentMainPart, '</w:body>');

        $this->tempDocumentMainPart = substr($this->tempDocumentMainPart, 0, (int) $end).$xml.substr($this->tempDocumentMainPart, (int) $end);
    }

    /**
     * @param  array<int, string>  $notes
     */
    private function notes(array $notes): string
    {
        return implode('', array_map(fn (string $note): string => $this->xml(new Text($note, ['size' => 9, 'color' => '6B7280'])), $notes));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $rows
     */
    private function categoriesTable(array $rows): Table
    {
        $table = new Table(self::TABLE_STYLE);
        $widths = [2700, 3100, 3800];

        $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);

        foreach (ConsultantCategory::LETTER_COLUMNS as $column => $title) {
            $table->addCell($widths[$column], ['bgColor' => '12294B'])->addText($title, ['bold' => true, 'size' => 9, 'color' => 'FFFFFF']);
        }

        foreach ($rows as $row) {
            $table->addRow(null, ['cantSplit' => true]);

            foreach ($row as $column => $text) {
                $table->addCell($widths[$column])->addText($text, ['size' => 9]);
            }
        }

        if ($rows === []) {
            $table->addRow(null, ['cantSplit' => true]);
            $table->addCell(array_sum($widths), ['gridSpan' => 3])->addText(ConsultantCategory::NONE_YET, ['size' => 9, 'color' => '475569']);
        }

        return $table;
    }

    private function annexureTable(SalaryAnnexure $annexure): Table
    {
        $table = new Table(self::TABLE_STYLE);
        $widths = [3200, 1600, 1600, 2800];
        $aligned = fn (int $column): array => in_array($column, [1, 2], true) ? ['alignment' => 'end'] : [];

        $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);

        foreach (SalaryAnnexure::columns() as $column => $title) {
            $table->addCell($widths[$column], ['bgColor' => '12294B'])->addText($title, ['bold' => true, 'size' => 9, 'color' => 'FFFFFF'], $aligned($column));
        }

        foreach ($annexure->rows as $row) {
            $table->addRow(null, ['cantSplit' => true]);

            if ($row['kind'] === SalaryAnnexure::HEADING) {
                $table->addCell(array_sum($widths), ['gridSpan' => 4])->addText($row['label'], ['size' => 8, 'color' => '475569'], ['keepNext' => true]);

                continue;
            }

            $isTotal = $row['kind'] === SalaryAnnexure::TOTAL;

            foreach ([$row['label'], $row['monthly'], $row['yearly'], $row['remark']] as $column => $text) {
                $table->addCell($widths[$column], $isTotal ? ['bgColor' => 'E8EDF5'] : [])->addText($text, ['size' => $column === 3 ? 8 : 9, 'bold' => $isTotal], $aligned($column));
            }
        }

        return $table;
    }

    private function table(SalaryBreakup $breakup): Table
    {
        $table = new Table(self::TABLE_STYLE);
        $right = ['alignment' => 'end'];

        $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);

        foreach (['Component' => [5000, []], 'Per month' => [2000, $right], 'Per year' => [2000, $right]] as $title => [$width, $paragraph]) {
            $table->addCell($width, ['bgColor' => 'F3F4F6'])->addText($title, ['bold' => true, 'size' => 10], $paragraph);
        }

        foreach (SalaryBreakupLines::of($breakup, forCandidate: true) as $line) {
            $table->addRow(null, ['cantSplit' => true]);

            if ($line['kind'] === SalaryBreakupLines::HEADING) {
                $table->addCell(9000, ['gridSpan' => 3])->addText($line['label'], ['size' => 9, 'color' => '6B7280'], ['keepNext' => true]);

                continue;
            }

            $font = ['size' => 10, 'bold' => $line['kind'] !== SalaryBreakupLines::AMOUNT];
            $cell = $line['kind'] === SalaryBreakupLines::RESULT ? ['bgColor' => 'F3F4F6'] : [];
            $label = $table->addCell(5000, $cell);
            $label->addText($line['label'], $font);

            if ($line['note'] !== null) {
                $label->addText($line['note'], ['size' => 8, 'color' => '6B7280']);
            }

            $table->addCell(2000, $cell)->addText($line['monthly'], $font, $right);
            $table->addCell(2000, $cell)->addText($line['yearly'], $font, $right);
        }

        return $table;
    }

    private function xml(AbstractElement $element): string
    {
        $writer = new XMLWriter;
        $class = 'PhpOffice\\PhpWord\\Writer\\Word2007\\Element\\'.class_basename($element);
        (new $class($writer, $element, false))->write();

        return $writer->getData();
    }
}
