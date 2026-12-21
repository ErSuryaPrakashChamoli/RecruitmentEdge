<?php

namespace App\Services\Salary;

use App\Services\SignaturePicture;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Shared\XMLWriter;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * A Word offer letter with its tables in it: the salary breakup where its ${salary_breakup} placeholder stands, or on a
 * page of its own at the end; the full Annexure A and the place to sign where a letter has their placeholders.
 */
class WordSalaryLetter extends TemplateProcessor
{
    public const string TITLE = 'Annexure A: Salary breakup';

    private const string PAGE_BREAK = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

    private const array NO_BORDERS = ['borderSize' => 0, 'borderTopStyle' => 'none', 'borderLeftStyle' => 'none', 'borderRightStyle' => 'none', 'borderBottomStyle' => 'none'];

    private const array TABLE_STYLE = ['borderSize' => 4, 'borderColor' => 'D1D5DB', 'cellMarginLeft' => 80, 'cellMarginRight' => 80, 'cellMarginTop' => 40, 'cellMarginBottom' => 40];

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
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>  $rows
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
                $cell->addText($side['picture'] !== null ? '${'.self::pictureTag($row, $column).'}' : '', [], ['spaceBefore' => $side['picture'] !== null ? 120 : 480, 'spaceAfter' => 0]);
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
